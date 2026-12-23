<?php
declare(strict_types=1);

namespace LotGD2\Game;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Game\Campaign\CampaignBus;
use LotGD2\Game\Error\InvalidActionError;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Rest\IdleFieldSleep;
use LotGD2\Game\Rest\PvpChallengeLock;
use LotGD2\Game\Scene\ExileNavigation;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\DragonTemplate;
use LotGD2\Game\Scene\SceneTemplate\FightTemplate;
use LotGD2\Game\Scene\SceneTemplate\HealerTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Scene\SceneTemplate\SceneTemplateInterface;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Kernel;
use LotGD2\Repository\SceneRepository;
use LotGD2\Security\PatronRoomAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsAlias(id: "lotgd2.game_loop", public: true)]
#[Autoconfigure(public: true)]
class GameLoop
{
    const string OnBeforeSameSceneChange = "lotgd2.event.GameLoop.BeforeSameSceneChange";
    public const string StageActionRevision = 'lots.discord.turn';

    private ContainerInterface $container;

    private ?Character $character = null;
    private bool $wentToSleep = false;

    public function __construct(
        readonly private Kernel $kernel,
        readonly private Stopwatch $stopwatch,
        readonly private EntityManagerInterface $entityManager,
        readonly private LoggerInterface $logger,
        readonly private EventDispatcherInterface $dispatcher,
        readonly private SceneRenderer $renderer,
        readonly private SceneRepository $sceneRepository,
        readonly private ActionService $actionService,
        readonly private NewDay $newDay,
        readonly private CampaignRest $rest,
        readonly private ?PatronRoomAccess $patronAccess = null,
        readonly private ?CampaignBus $campaignBus = null,
        readonly private ?IdleFieldSleep $idleSleep = null,
        readonly private ?PvpChallengeLock $challengeLock = null,
        readonly private ?ExileNavigation $exileNavigation = null,
        readonly private ?SpecialtyHandler $specialtyHandler = null,
    ) {
        $this->container = $this->kernel->getContainer();
    }

    public function getCharacter(): ?Character
    {
        return $this->character;
    }

    public function setCharacter(?Character $character): self
    {
        $this->character = $character;
        return $this;
    }

    public function save(Stage $stage): void
    {
        $this->entityManager->persist($stage);
        $this->entityManager->flush();
    }

    public function getStage(Character $character): Stage
    {
        $existing = $character->stage;
        // Web reads can now change the day. Use the same character lock as Discord and actions,
        // then re-read so simultaneous clients cannot both grant the new day's rewards.
        if ($character->id !== null && ($this->challengeLock !== null || $this->idleSleep !== null || $existing === null || $this->rest->isSleeping($existing) || $this->shouldRollOver($existing) || PatronRoomAccess::isInside($existing))
            && !$this->entityManager->getConnection()->isTransactionActive()
        ) {
            return $this->entityManager->getConnection()->transactional(function () use ($character): Stage {
                $this->refreshForUpdate($character);
                return $this->loadWithActivity($character);
            });
        }

        return $this->loadWithActivity($character);
    }

    private function loadWithActivity(Character $character): Stage
    {
        if (($waiting = $this->challengeLock?->waitingStage($character)) !== null) {
            return $waiting;
        }
        $notice = $this->idleSleep?->arrive($character);
        $stage = $character->stage;
        // Choosing a character is the wake-up action. A live incoming challenge
        // still has priority above, so logging in cannot erase a fight in progress.
        if ($stage !== null && $this->rest->isSleeping($stage)) {
            $wakeNotice = $this->rest->wake($stage);
            $stage->setProperty(self::StageActionRevision, bin2hex(random_bytes(12)));
            if (!$this->rollOver($stage)) {
                $scene = $stage->scene ?? $this->sceneRepository->getDefaultScene();
                $this->renderer->render($stage, $scene);
                if ($scene->templateClass !== null) {
                    $this->renderer->renderOnSceneChange($stage, $scene, new Action(scene: $scene));
                }
                $stage->setProperty('lots.restMenu', false);
                $this->rest->addActions($stage);
                $this->campaignBus?->sync($stage);
            }
            if ($wakeNotice !== null) {
                $stage->addParagraph(new Paragraph(id: 'lots.rest.message', text: $wakeNotice));
            }
            $this->save($stage);
            return $stage;
        }
        $stage = $this->loadStage($character);
        if ($notice !== null) {
            $this->describeIdleWake($stage, $notice);
            $this->save($stage);
        }
        return $stage;
    }

    private function describeIdleWake(Stage $stage, ?string $notice): void
    {
        if ($notice !== null) {
            $stage->addParagraph(new Paragraph(id: 'lots.rest.idleWake', text: $notice));
        }
    }

    private function loadStage(Character $character): Stage
    {
        $created = $character->stage === null;
        $stage = $character->stage ?? $this->renderer->renderDefault($character);
        $scene = $stage->scene;
        $location = $scene?->properties["lots.location"] ?? null;

        if ($this->rest->isSleeping($stage) || $this->rest->isDueling($stage)) {
            return $stage;
        }

        if ($this->rollOver($stage) || $this->leaveRevokedPatronRoom($stage)) {
            $this->save($stage);
        } elseif ($scene !== null && (
            ($location === "inn" && $stage->getProperty("lots.innVersion") !== PoliticalInnTemplate::VERSION)
            || ($location === "healer" && $stage->getProperty("lots.healerVersion") !== HealerTemplate::VERSION)
        )) {
            $this->renderer->render($stage, $scene);
            $this->renderer->renderOnSceneChange($stage, $scene, new Action());
            $stage->setProperty("lots.restMenu", false);
            $this->rest->addActions($stage);
            $this->save($stage);
        } else {
            $restChanged = !isset($stage->paragraphs[CampaignBus::DQ_VISIT]) && $this->rest->addActions($stage);
            $busChanged = $this->campaignBus?->sync($stage);
            // Reconnect saved Wilderness stages rendered before the flee-navigation fix.
            $wildernessChanged = $location === 'forest'
                && isset($stage->actionGroups[FightTemplate::ActionGroupSearch])
                && !isset($stage->actionGroups[SceneRenderer::WILDERNESS_ROUTES]);
            if ($wildernessChanged) {
                if (isset($stage->actionGroups[ActionGroup::EMPTY])) {
                    $empty = $stage->actionGroups[ActionGroup::EMPTY];
                    $empty->setActions(array_filter($empty->getActions(),
                        static fn (Action $action): bool => !in_array($action->reference,
                            ['lots.location.healer', 'lots.location.village'], true)));
                }
                $this->renderer->addActions($stage, $scene);
                $stage->actionGroups[FightTemplate::ActionGroupSearch]->setWeight(-100);
            }
            $specialtyChanged = SpecialtyHandler::labelSelection($stage);
            $selectionHelpChanged = $this->specialtyHandler?->addSelectionSkillHelp($stage);
            $battleHelpChanged = $this->specialtyHandler?->refreshBattleSkillHelp($stage);
            if ($restChanged || $busChanged || $wildernessChanged || $specialtyChanged || $selectionHelpChanged || $battleHelpChanged || $created) {
                $this->save($stage);
            }
        }

        $oldExileText = $stage->paragraphs['lotgd2.paragraph.fightTemplate.tooTired'] ?? null;
        if ($stage->scene?->getProperty('lots.location') === 'graveyard' && $oldExileText !== null
            && str_starts_with($oldExileText->text, 'You are out of relevance or exile turns.')
        ) {
            $stage->addParagraph(new Paragraph(id: $oldExileText->id, text: FightTemplate::ExileExhaustedText));
        }

        if ($this->exileNavigation?->sanitize($stage)) {
            $this->save($stage);
        }

        return $stage;
    }

    private function leaveRevokedPatronRoom(Stage $stage): bool
    {
        if (!PatronRoomAccess::isInside($stage) || $this->patronAccess?->allows($stage->owner)) {
            return false;
        }
        $stage->setProperty(PatronRoomAccess::INSIDE, false);
        $this->renderer->render($stage, $stage->scene);
        $this->renderer->renderOnSceneChange($stage, $stage->scene, new Action());
        $stage->setProperty('lots.restMenu', false);
        $this->rest->addActions($stage);
        return true;
    }

    private function shouldRollOver(Stage $stage): bool
    {
        $scene = $stage->scene;
        // Preserve onboarding, special events, sleeping and PvP, and the final challenge.
        // A new day dismisses ordinary encounters without resolving them as wins or losses.
        if ($scene === null || $scene->templateClass === DragonTemplate::class
            || $scene->getProperty('lots.event') !== null
            || $this->rest->isSleeping($stage) || $this->rest->isDueling($stage)
        ) {
            return false;
        }

        return $this->newDay->isNewDay($stage->owner);
    }

    private function rollOver(Stage $stage): bool
    {
        if (!$this->shouldRollOver($stage)) {
            return false;
        }

        $scene = $stage->scene;
        if (in_array($scene->getProperty('lots.location'), ['graveyard', 'resurrection'], true)) {
            $scene = $this->sceneRepository->getDefaultScene() ?? $scene;
        }
        $this->newDay->render($stage, new Action(scene: $scene), $scene);
        return true;
    }

    private function refreshForUpdate(Character $character): void
    {
        $this->entityManager->refresh($character, LockMode::PESSIMISTIC_WRITE);
        if ($character->stage !== null) {
            $this->entityManager->refresh($character->stage, LockMode::PESSIMISTIC_WRITE);
        }
    }

    public function wentToSleep(): bool
    {
        return $this->wentToSleep;
    }

    public function takeAction(
        Character $character,
        string $action,
    ): Stage {
        $this->wentToSleep = false;
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            // The Discord command already locks this character before loading its stage.
            return $this->applyAction($character, $action);
        }

        return $connection->transactional(function () use ($character, $action): Stage {
            $this->refreshForUpdate($character);
            return $this->applyAction($character, $action);
        });
    }

    private function applyAction(Character $character, string $action): Stage
    {
        if (($waiting = $this->challengeLock?->waitingStage($character)) !== null) {
            return $waiting;
        }
        $notice = $this->idleSleep?->arrive($character);
        $stage = $character->stage;
        if ($stage === null) {
            return $this->loadStage($character);
        }
        if ($this->rollOver($stage) || $this->leaveRevokedPatronRoom($stage)) {
            $this->describeIdleWake($stage, $notice);
            $this->save($stage);
            return $stage;
        }

        $this->logger->debug("Take action{$action} for character with id={$character->id}");
        $currentScene = $stage->scene;
        $renderDefault = true;

        $selectedAction = $this->actionService->getActionById($stage, $action);

        if (!$selectedAction) {
            if ($currentScene === null && $stage->getProperty(NewDay::PendingStageProperty)) {
                if ($notice !== null) {
                    $this->describeIdleWake($stage, $notice);
                    $this->save($stage);
                }
                return $stage;
            }
            throw new InvalidActionError("The action with the id {$action} is not valid.");
        }

        // A previously rendered button is not permission to enter a living scene while exiled.
        if (!$this->rest->isSleeping($stage) && !$this->rest->isDueling($stage)
            && $this->exileNavigation?->permits($stage, $selectedAction) === false) {
            if ($this->exileNavigation->sanitize($stage)) {
                $this->save($stage);
            }
            return $stage;
        }

        if ($this->rest->isSleeping($stage) && $selectedAction->getParameter('lots.rest') !== 'wake') {
            throw new InvalidActionError('Wake up before taking another action.');
        }

        if ($this->rest->isDueling($stage) && !in_array($selectedAction->getParameter('lots.rest'),
            ['duel-attack', 'duel-flee', 'duel-skill'], true)) {
            throw new InvalidActionError('Finish the player fight first.');
        }

        // Fight rounds can keep the exact same action IDs. Invalidate Discord buttons
        // after a move on either client, while holding the shared character lock.
        $stage->setProperty(self::StageActionRevision, bin2hex(random_bytes(12)));

        if ($this->campaignBus?->handle($stage, $selectedAction)) {
            $this->describeIdleWake($stage, $notice);
            $this->save($stage);
            return $stage;
        }

        $this->stopwatch->start("lotgd.GameLoop.takeAction");
        $wasSleeping = $this->rest->isSleeping($stage);
        $restNotice = $this->rest->handle($stage, $selectedAction);
        $targetScene = $this->sceneRepository->find($selectedAction->sceneId);

        if ($targetScene !== $currentScene) {
            $skipOnSceneLeave = (bool)($selectedAction->getParameters()["lotgd.scene.skipOnSceneLeave"] ?? false);
            $skipOnSceneEnter = (bool)($selectedAction->getParameters()["lotgd.scene.skipOnSceneEnter"] ?? false);

            if ($currentScene?->templateClass !== null and !$skipOnSceneLeave) {
                $renderDefault = $this->renderOnSceneLeave($stage, $selectedAction, $currentScene, $targetScene);
            }

            if ($renderDefault && $this->newDay->isNewDay($character)) {
                // It is a new day.
                $this->newDay->render($stage, $selectedAction, $targetScene);
                $renderDefault = false;
            }

            if ($renderDefault && $targetScene?->templateClass !== null and !$skipOnSceneEnter) {
                $renderDefault = $this->renderOnSceneEnter($stage, $selectedAction, $currentScene, $targetScene);
            }
        } elseif ($selectedAction->getParameter('lots.rest') === null) {
            $sceneChangeEvent = new StageChangeEvent($character->stage, $selectedAction, $currentScene);
            $sceneChangeEvent = $this->dispatcher->dispatch($sceneChangeEvent, self::OnBeforeSameSceneChange);

            if ($sceneChangeEvent->isPropagationStopped()) {
                $renderDefault = false;
            }
        }

        if ($renderDefault) {
            $this->logger->debug("Rendering scene");

            $stage = $this->renderer->render($character->stage, $targetScene);
            $stage->setProperty(NewDay::PendingStageProperty, false);

            // Allow the scene template to change the scene
            if ($targetScene->templateClass) {
                $this->renderer->renderOnSceneChange($character->stage, $targetScene, $selectedAction);
            }
            $stage->setProperty('lots.restMenu', false);
            $this->rest->present($stage, $selectedAction, $restNotice);
            $this->campaignBus?->sync($stage);
        }

        if (!$this->rest->isSleeping($stage) && !$this->rest->isDueling($stage)) {
            $this->exileNavigation?->sanitize($stage);
        }
        $this->describeIdleWake($stage, $notice);
        $this->save($stage);
        $this->wentToSleep = !$wasSleeping && $this->rest->isSleeping($stage);

        $this->stopwatch->stop("lotgd.GameLoop.takeAction");
        return $stage;
    }

    /**
     * @param Stage $stage
     * @param Action $selectedAction
     * @param Scene $currentScene
     * @param ?Scene $targetScene
     * @return bool True if default should be rendered (= nothing happened onSceneLeave)
     */
    public function renderOnSceneLeave(Stage $stage, Action $selectedAction, Scene $currentScene, ?Scene $targetScene): bool
    {
        $this->logger->debug("Calling onSceneLeave");

        // Clear actions
        $stage->clearActionGroups();
        $this->actionService->addDefaultActionGroups($stage);

        // Connect the stage to the target scene
        $selectedAction->title = "Continue";
        $selectedAction->setParameter("lotgd.loop.skipOnSceneLeave", true);
        $stage->addAction(ActionGroup::EMPTY, $selectedAction);

        /** @var SceneTemplateInterface<array<string, mixed>> $currentSceneTemplate */
        $currentSceneTemplate = $this->container->get($currentScene->templateClass);
        $currentSceneTemplate->setSceneChangeParameter($stage, $selectedAction, $targetScene, $currentScene);
        $reply = $currentSceneTemplate->onSceneLeave();

        $renderDefault = !$reply;
        return $renderDefault;
    }

    /**
     * @param Stage $stage
     * @param Action $selectedAction
     * @param Scene|null $currentScene
     * @param Scene $targetScene
     * @return bool True if default should be rendered (= nothing happened onSceneEnter)
     */
    public function renderOnSceneEnter(Stage $stage, Action $selectedAction, ?Scene $currentScene, Scene $targetScene): bool
    {
        $this->logger->debug("Calling onSceneEnter");

        /** @var SceneTemplateInterface<array<string, mixed>> $targetSceneTemplate */
        $targetSceneTemplate = $this->container->get($targetScene->templateClass);
        $targetSceneTemplate->setSceneChangeParameter($stage, $selectedAction, $targetScene, $currentScene);
        $reply = $targetSceneTemplate->onSceneEnter();

        $renderDefault = !$reply;
        return $renderDefault;
    }
}

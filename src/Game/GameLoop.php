<?php
declare(strict_types=1);

namespace LotGD2\Game;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Game\Error\InvalidActionError;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\RaceHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Scene\SceneTemplate\SceneTemplateInterface;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Kernel;
use LotGD2\Repository\SceneRepository;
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

    private ContainerInterface $container;

    private ?Character $character = null;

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
        readonly private RaceHandler $race,
        readonly private SpecialtyHandler $specialty,
        readonly private CampaignRest $rest,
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
        $created = $character->stage === null;
        $stage = $character->stage ?? $this->renderer->renderDefault($character);
        $scene = $stage->scene;
        $location = $scene?->properties["lots.location"] ?? null;

        if ($this->rest->isSleeping($stage) || $this->rest->isDueling($stage)) {
            return $stage;
        }

        // A first visit goes straight to the existing party/specialty flow.
        // Its intermediate screens have no scene; keep their choices on refresh.
        if ($scene !== null && $location === "village"
            && $character->getProperty(NewDay::LastNewDayProperty) === null
            && (!$this->race->hasRace($character) || !$this->specialty->hasMainSpecialty($character))
        ) {
            $this->newDay->render($stage, new Action(scene: $scene), $scene);
            $this->save($stage);
        } elseif ($scene !== null && $location === "inn" && $stage->getProperty("lots.innVersion") !== PoliticalInnTemplate::VERSION) {
            $this->renderer->render($stage, $scene);
            $this->renderer->renderOnSceneChange($stage, $scene, new Action());
            $stage->setProperty("lots.restMenu", false);
            $this->rest->addActions($stage);
            $this->save($stage);
        } elseif ($this->rest->addActions($stage) || $created) {
            $this->save($stage);
        }

        return $stage;
    }

    public function takeAction(
        Character $character,
        string $action,
    ): Stage {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            // The Discord command already locks this character before loading its stage.
            return $this->applyAction($character, $action);
        }

        return $connection->transactional(function () use ($character, $action): Stage {
            $this->entityManager->refresh($character, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if ($character->stage !== null) {
                $this->entityManager->refresh($character->stage, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            }
            return $this->applyAction($character, $action);
        });
    }

    private function applyAction(Character $character, string $action): Stage
    {
        $this->stopwatch->start("lotgd.GameLoop.takeAction");
        $this->logger->debug("Take action{$action} for character with id={$character->id}");

        $stage = $character->stage;
        $currentScene = $stage->scene;
        $renderDefault = true;

        $selectedAction = $this->actionService->getActionById($stage, $action);

        if (!$selectedAction) {
            throw new InvalidActionError("The action with the id {$action} is not valid.");
        }

        if ($this->rest->isSleeping($stage) && $selectedAction->getParameter('lots.rest') !== 'wake') {
            throw new InvalidActionError('Wake up before taking another action.');
        }

        if ($this->rest->isDueling($stage) && !in_array($selectedAction->getParameter('lots.rest'),
            ['duel-attack', 'duel-flee', 'duel-skill'], true)) {
            throw new InvalidActionError('Finish the player fight first.');
        }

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

            // Allow the scene template to change the scene
            if ($targetScene->templateClass) {
                $this->renderer->renderOnSceneChange($character->stage, $targetScene, $selectedAction);
            }
            $stage->setProperty('lots.restMenu', false);
            $this->rest->present($stage, $selectedAction, $restNotice);
        }

        $this->save($stage);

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
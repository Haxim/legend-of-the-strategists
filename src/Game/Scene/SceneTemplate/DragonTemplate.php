<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Attribute\TemplateType;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Battle\Fighter;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Event\CharacterChangeEvent;
use LotGD2\Event\SimpleStageParameterEvent;
use LotGD2\Form\Scene\SceneTemplate\DragonTemplateType;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Social\MorningBriefing;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Handler\BuffHandler;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Scene\SceneAttachment\BattleAttachment;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use LotGD2\Repository\SceneRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @phpstan-type DragonTemplateConfiguration array{
 *     dragonName: string,
 *     dragonWeapon: string,
 *     text: array{
 *         fightIntro: string,
 *         epilogue: string,
 *     },
 *  }
 * @implements SceneTemplateInterface<DragonTemplateConfiguration>
 */
#[Autoconfigure(public: true)]
#[TemplateType(DragonTemplateType::class)]
class DragonTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;
    use DefaultFightTrait { onFightLost as private applyFightLoss; }

    const string OnCharacterReset = 'lotgd2.event.DragonTemplate.characterReset';
    const string OnCharacterResetDragonCounterParameter = 'lotgd2.event.DragonTemplate.characterReset.dk';

    public function __construct(
        readonly private LoggerInterface          $logger,
        readonly private EventDispatcherInterface $eventDispatcher,
        readonly private AttachmentRepository     $attachmentRepository,
        readonly private SceneRepository          $sceneRepository,
        readonly private Battle                   $battle,
        readonly private NewDay                   $newDay,
        readonly private HandlerRegistry          $handlerRegistry,
        readonly private ActionService            $actionService,
        readonly private GameStateService         $gameStateService,
        readonly private ?CampaignContent $campaignContent = null,
        readonly private ?MorningBriefing $briefing = null,
    ) {

    }

    public function onSceneChange(): void
    {
        $op = $this->action->getParameter("op") ?? null;

        match($op) {
            default => $this->defaultAction(),
            "start" => $this->startFight(),
            "epilogue" => $this->epilogueAction(),
        };
    }

    public function getStage(): Stage
    {
        return $this->stage;
    }

    public function getScene(): Scene
    {
        return $this->scene;
    }

    public function addDefaultActions(Stage $stage, Scene $scene, Character $character): void
    {
        if (isset($stage->paragraphs["lotgd2.paragraph.dragonTemplate.fightWon"])) {
            return;
        }
        if (isset($scene->properties["lots.location"]) && ($character->level < 15 || !$this->handlerRegistry->get(HealthHandler::class)->isAlive($character))) {
            return;
        }
        $campaign = isset($scene->properties["lots.location"]) ? $this->campaignContent->campaign($character) : null;
        $dragonName = $scene->templateConfig["dragonName"] ?? (new DragonTemplateType()->getDefaultData()["dragonName"]);

        $stage->addAction(
            actionGroup: ActionGroup::EMPTY,
            action: new Action(
                scene: $scene,
                title: $campaign !== null ? $this->campaignContent->table("world.json")["locations"][1]["actions"]["boss"] : "Seek out {$dragonName}",
                parameters: [
                    "op" => "start"
                ],
            )
        );
    }

    public function defaultAction(): void
    {
        if (isset($this->scene->properties["lots.location"])) {
            $campaign = $this->campaignContent->campaign($this->character);
            $this->stage->addParagraph(new Paragraph(id: "lots.campaign", text: $campaign["description"]));
        }
        $this->addDefaultActions($this->stage, $this->scene, $this->character);
    }

    public function startFight(): void
    {
        if (isset($this->scene->properties["lots.location"]) && ($this->character->level < 15 || !$this->handlerRegistry->get(HealthHandler::class)->isAlive($this->character))) {
            $this->defaultAction();
            return;
        }
        $themed = isset($this->scene->properties["lots.location"]);
        $description = $themed
            ? $this->campaignContent->campaign($this->character)["boss_intro"]
            : ($this->scene->templateConfig["text"]["fightIntro"] ?? null);

        $attachment = $this->attachmentRepository->findOneBy(["attachmentClass" => BattleAttachment::class]);

        // No attachment - fail early
        if ($attachment === null) {
            $this->logger->critical("Cannot attach attachment " . BattleAttachment::class . ": Not installed.");

            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.dragonTemplate.startFightFailed",
                    text: <<<TXT
                        The dragon suddenly withdraws into the inner caves, closing its path with a 
                        huge boulder. You don't much of a choice but to leave, and maybe inform the gods of this unnatural
                        behaviour.
                        TXT,
                )
            ];

            return;
        }

        $this->stage->clearActionGroups();

        $dragon = $themed ? $this->campaignContent->boss($this->character) : new Fighter(
            name: $this->scene->templateConfig["dragonName"] ?? "The Green Dragon",
            level: 18,
            weapon: $this->scene->templateConfig["dragonWeapon"] ?? "Great Flaming Maw",
            health: 150, # 300
            attack: 31, #45,
            defense: 15, #25,
        );

        $battleState = $this->battle->start($this->character, $dragon, $this->gameStateService, allowFlee: false);
        $params = ["op" => "fight"];
        $this->battle->addFightActions($this->stage, $this->scene, $battleState, $this->character, $params);

        $this->stage->addAttachment($attachment, data: [
            "battleState" => $battleState,
        ]);

        if ($description !== null) {
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.dragonTemplate.startFight",
                    text: $description,
                    context: [
                        "badGuy" => $dragon,
                    ],
                )
            ];
        } else {
            $this->stage->paragraphs = [];
        }
    }

    public function onFightWon(SimpleStageParameterEvent $event, BattleState $battleState): void
    {
        $description = <<<TEXT
            With a mighty final blow, <l:highlight>{{ badGuy.name }}</l:highlight> lets out a tremendous bellow and falls at your feet, dead at last.
            TEXT;

        $description = $battleState->badGuy->kwargs["textDefeated"] ?? $description;
        $themed = isset($event->scene->properties["lots.location"]);
        $this->logger->debug("{$event->character->id}: Campaign victory.");

        $this->actionService->resetActionGroups($event->stage);
        $event->stage->addAction(
            ActionGroup::EMPTY,
            new Action(
                scene: $event->scene,
                title: "Continue",
                parameters: [
                    "op" => "epilogue",
                    "victories" => $themed ? $this->campaignContent->victories($event->character) : null,
                    "flawless" => !$battleState->tookDamage,
                ]
            )
        );

        $event->stage->paragraphs = [
            new Paragraph(
                id: "lotgd2.paragraph.dragonTemplate.fightWon",
                text: $description,
                context: [
                    "badGuy" => $battleState->badGuy,
                ],
            )
        ];
    }

    public function onFightLost(SimpleStageParameterEvent $event, BattleState $battleState): void
    {
        $this->applyFightLoss($event, $battleState);
        if (isset($event->scene->properties["lots.location"])) {
            $event->stage->paragraphs = [new Paragraph(
                id: "lots.campaign.defeat",
                text: $this->campaignContent->campaign($event->character)["defeat_text"],
            )];
            foreach ($this->sceneRepository->findByTag("lots.graveyard") as $scene) {
                $event->stage->addAction(ActionGroup::EMPTY, new Action($scene, $scene->title));
            }
        }
    }

    public function epilogueAction(): void
    {
        $startingVictories = $this->action->getParameter("victories");
        $themed = isset($this->scene->properties["lots.location"]);
        if ($startingVictories !== null && $startingVictories !== $this->campaignContent->victories($this->character)) {
            $this->defaultAction();
            return;
        }
        $this->actionService->resetActionGroups($this->stage);
        $this->stage->title = "Victory!";
        $description = $themed
            ? $this->campaignContent->campaign($this->character)["victory_text"]
            : ($this->scene->templateConfig["text"]["epilogue"] ?? null);

        $this->stage->addAction(ActionGroup::EMPTY, new Action(
            scene: $this->sceneRepository->getDefaultScene(),
            title: "Continue",
        ));

        $this->handlerRegistry->get(DragonCounterHandler::class)->incrementDragonCounter($this->character);
        $this->newDay->resetNewDay($this->character);

        if ($description !== null) {
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.dragonTemplate.epilogue",
                    text: $description,
                    context: [],
                )
            ];
        } else {
            $this->stage->paragraphs = [];
        }

        $this->resetCharacter();
        if ($themed) {
            $this->handlerRegistry->get(BuffHandler::class)->setBuffs($this->character, []);
            $this->character->setProperty(TrainingTemplate::SeenMasterProperty, false);
            $bank = $this->character->getProperty("bank", []);
            unset($bank[BankTemplate::DefaultBankAccountName]);
            $this->character->setProperty("bank", $bank);
            $wins = $this->campaignContent->victories($this->character);
            $this->briefing?->victory($this->character, $wins);
            $wealth = $this->handlerRegistry->get(WealthHandler::class);
            $flawless = $this->action->getParameter("flawless", false);
            $wealth->setGold($this->character, min(300, ($wins + 1) * 50) + ($flawless ? 150 : 0));
            $wealth->addGems($this->character, min(10, max(0, $wins - 7)) + ($flawless ? 1 : 0));
            $health = $this->handlerRegistry->get(HealthHandler::class);
            $health->heal($this->character);
            $health->setTurns($this->character);
            $this->character->setProperty("lots.lastVictory", (new \DateTimeImmutable())->format(DATE_ATOM));
        }
    }

    public function resetCharacter(): void
    {
        $characterBefore = clone $this->character;

        $this->character->level = 1;

        $this->eventDispatcher->dispatch(
            event: new CharacterChangeEvent(
                $this->character,
                $characterBefore,
                $this->stage,
                parameters: [
                    self::OnCharacterResetDragonCounterParameter => $this->handlerRegistry->get(DragonCounterHandler::class)->getDragonCounter($this->character)
                ]
            ),
            eventName: self::OnCharacterReset
        );
    }
}

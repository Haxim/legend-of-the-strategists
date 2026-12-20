<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Attribute\TemplateType;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Event\SimpleStageParameterEvent;
use LotGD2\Repository\SceneRepository;
use LotGD2\Entity\DataObject\Chance;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Form\Scene\SceneTemplate\FightTemplateType;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Error\SpecialNotFoundError;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneAttachment\BattleAttachment;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Repository\AttachmentRepository;
use LotGD2\Repository\CreatureRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @phpstan-type FightTemplateConfiguration array{
 *     searchFightAction: string,
 *     searchSlummingAction: string,
 *     searchThrillseekingAction: string,
 *     specialChance: Chance,
 * }
 * @implements SceneTemplateInterface<FightTemplateConfiguration>
 */
#[Autoconfigure(public: true)]
#[TemplateType(FightTemplateType::class)]
class FightTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;
    use DefaultFightTrait { onFightWon as private applyFightWin; onFightLost as private applyFightLoss; }

    public const string ExileExhaustedText = "There’s nothing more to fight for here this news cycle. Restore your relevance, make a comeback, or wait for the next cycle.";
    const string ActionGroupSearch = "lotgd2.actionGroup.fightTemplate.search";

    public function __construct(
        private readonly Security                 $security,
        private readonly LoggerInterface          $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly AttachmentRepository     $attachmentRepository,
        private readonly DiceBagInterface         $diceBag,
        private readonly CreatureRepository       $creatureRepository,
        private readonly Battle                   $battle,
        private readonly HandlerRegistry          $handlerRegistry,
        private readonly SpecialService           $specialService,
        private readonly GameStateService         $gameStateService,
        private readonly ?CampaignContent $campaignContent = null,
        private readonly ?SceneRepository $scenes = null,
    ) {
    }

    public function onSceneChange(): void
    {
        $op = $this->action->getParameter("op");
        $this->logger->debug("Called FightTemplate::onSceneChange, op={$op}");

        if ($op === "cheat" and $this->security->isGranted("ROLE_CHEATS_ENABLED")) {
            $this->handleCheats($this->action->getParameter("what"));
        }

        match($op) {
            "search" => $this->searchAction(),
            "restore-spirit" => $this->restoreSpiritAction(),
            default => $this->defaultAction(),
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

    /**
     * Offers the default scene but adds navigation to pick battles.
     * @return void
     */
    public function defaultAction(): void
    {
        $this->logger->debug("Called FightTemplate::defaultAction");

        if (($this->scene->properties["lots.location"] ?? null) === "graveyard") {
            $this->stage->addParagraph(new Paragraph(id: "lots.exile.favour",
                text: "Comeback support: {{ favour }}/{{ required }}.",
                context: ["favour" => $this->character->getProperty(PoliticalWorldTemplate::FAVOUR, 0),
                    "required" => PoliticalWorldTemplate::COMEBACK_COST]));
        } elseif ($this->handlerRegistry->get(HealthHandler::class)->isAlive($this->character) === false) {
            $this->stage->addParagraph(new Paragraph(
                id: "lotgd2.paragraph.fightTemplate.isDeadMessage",
                text: "Your credibility has run out. You are in political exile.",
            ));
        }

        $this->addDefaultActions($this->stage ,$this->scene, $this->character);
    }

    /**
     * Searches for a
     * @return void
     */
    public function searchAction(): void
    {
        $area = $this->scene->properties["lots.location"] ?? null;
        $themed = in_array($area, ["forest", "graveyard"], true);
        $battleText = $themed ? $this->campaignContent->table("world.json")["battle_text"] : [];
        $exile = $area === "graveyard";
        $health = $this->handlerRegistry->get(HealthHandler::class);
        if ($health->isAlive($this->character) === $exile) {
            $this->defaultAction();
            return;
        }
        if (($exile ? $health->getExileTurns($this->character) : $health->getTurns($this->character)) <= 0
            || ($exile && $health->getSpirit($this->character) <= 0)) {
            $this->defaultAction();
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.fightTemplate.tooTired",
                    text: $exile
                        ? ($health->getExileTurns($this->character) <= 0
                            ? "You’re out of comeback efforts this news cycle. Make a comeback if you can, or wait for the next cycle."
                            : self::ExileExhaustedText)
                        : ($battleText["no_turns"] ?? "You are too tired to search the forest any longer today. Perhaps tomorrow you will have more energy."),
                )
            ];

            return;
        }

        if ($area === 'forest' && $this->specialService->tryForestDiscovery($this->stage)) {
            return;
        }

        $specialChance = $this->scene->templateConfig["specialChance"] ?? 0.14;

        // Handle specials
        if ($this->diceBag->chance($specialChance)) {
            $this->logger->debug("FightTemplate::searchAction, special event triggered.");
            try {
                $this->specialService->runSpecial($this->stage);

                // Stop execution if exception was not thrown.
                return;
            } catch (SpecialNotFoundError $e) {
                $this->logger->debug("FightTemplate::searchAction, no special found.");
            }

            // Continue as normal if exception was caught; in this case, there are no specials available and we pretend
            //  everything is working as expected.
        }

        $difficulty = (int) $this->action->getParameter("level", 0);
        $opponents = $themed ? $this->campaignContent->encounter($this->character, $difficulty, $area) : [];
        $creature = $themed ? array_shift($opponents) : $this->creatureRepository->getRandomCreature(
            max(1, $this->character->level + $difficulty + $this->getRandomLevelChange())
        );

        if (!$creature) {
            $this->addDefaultActions($this->stage, $this->scene, $this->character);
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.fightTemplate.tooPeaceful",
                    text: "This place looks very peaceful.",
                )
            ];
            $this->logger->critical("Character {$this->character->id} did not find any creatures");
            return;
        }

        $this->logger->debug("Found a creature to battle. {$creature->name}, level: {$creature->level}, health: {$creature->health}");

        // Find attachment
        $attachment = $this->attachmentRepository->findOneByAttachmentClass(BattleAttachment::class);

        if ($attachment) {
            if ($exile) {
                $health->spendExileTurn($this->character);
            } else {
                $health->decrementTurns($this->character);
            }
            $battleState = $this->battle->start($this->character, $creature, $this->gameStateService);
            $battleState->reserveOpponents = $opponents;
            $battleState->allowsEmergencyEndorsement = $area === "forest";
            if ($exile) {
                $battleState->exile = true;
                $battleState->goodGuy->maxHealth = $health->getMaxSpirit($this->character);
                $battleState->goodGuy->health = $health->getSpirit($this->character);
                [$battleState->goodGuy->attack, $battleState->goodGuy->defense] = $this->campaignContent->exileCombatStats($this->character);
            }

            $this->stage->addAttachment($attachment, data: [
                "battleState" => $battleState,
            ]);

            $params = ["op" => "fight"];

            $surprised = $this->diceBag->chance(0.25);
            $params["surprise"] = !$surprised;
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.fightTemplate.encounter",
                    text: $battleText[$surprised ? "surprised" : "intro"] ?? "You encounter {{ badGuy.name }}.",
                    context: ["badGuy" => [
                        "name" => $battleState->badGuy->name,
                        "weapon" => $battleState->badGuy->weapon,
                    ]],
                ),
            ];
            if ($opponents) {
                $this->stage->addParagraph(new Paragraph(id: "lots.encounter.group", text: "Also in this encounter: {{ opponents }}.",
                    context: ["opponents" => implode(", ", array_column($opponents, "name"))]));
            }

            $this->stage->clearActionGroups();
            $this->battle->addFightActions($this->stage, $this->scene, $battleState, $this->character, $params);
        } else {
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.fightTemplate.noMonstersFound",
                    text: "You are too blind to see any monsters. Maybe pray to the gods and ask for why that is?",
                )
            ];

            $this->logger->critical("Cannot attach attachment " . BattleAttachment::class . ": Not installed.");

            $this->addDefaultActions($this->stage, $this->scene, $this->character);
        }
    }

    /**
     * Adds the actions required to search for a fight. The level action parameter defines the difficulty.
     * @param Stage $stage
     * @param Scene $scene
     * @param Character $character
     * @return void
     */
    public function addDefaultActions(
        Stage $stage,
        Scene $scene,
        Character $character,
    ): void {
        $exile = ($scene->properties["lots.location"] ?? null) === "graveyard";
        $health = $this->handlerRegistry->get(HealthHandler::class);
        if ($health->isAlive($character) !== $exile
            && (!$exile || ($health->getExileTurns($character) > 0 && $health->getSpirit($character) > 0))) {
            $actionGroup = new ActionGroup(self::ActionGroupSearch, $scene->title,
                weight: $scene->getProperty('lots.location') === 'forest' ? -100 : 0);

            $actionGroup->addAction(
                new Action(
                    scene: $scene,
                    title: $scene->templateConfig["searchFightAction"],
                    parameters: [
                        "op" => "search",
                        "level" => 0,
                    ]
                )
            );

            // Only allow searching for easy battles if the level is larger than 1.
            //  Enemies can only be level 1 or higher, so it wouldn't make sense
            //  to offer this option on level 1.
            if (!$exile && $stage->owner->level > 1) {
                $actionGroup->addAction(
                    new Action(
                        scene: $scene,
                        title: $scene->templateConfig["searchSlummingAction"] ?? "Go slumming",
                        parameters: [
                            "op" => "search",
                            "level" => -1,
                        ]
                    )
                );
            }

            $actionGroup->addAction(
                new Action(
                    scene: $scene,
                    title: $scene->templateConfig["searchThrillseekingAction"] ?? "Go thrillseeking",
                    parameters: [
                        "op" => "search",
                        "level" => 1,
                    ]
                )
            );

            $stage->addActionGroup($actionGroup);
        }

        if ($exile && !$health->isAlive($character)) {
            $cost = $this->spiritRecoveryCost($health, $character);
            $support = (int) $character->getProperty(PoliticalWorldTemplate::FAVOUR, 0);
            if ($cost > 0 && $health->getExileTurns($character) > 0
                && $support >= $cost && $support < PoliticalWorldTemplate::COMEBACK_COST) {
                $stage->addAction(ActionGroup::EMPTY,
                    new Action($scene, "Restore relevance ({$cost} Comeback Support)", ["op" => "restore-spirit"]));
            }
        }

        if ($this->security->isGranted("ROLE_CHEATS_ENABLED")) {
            $cheatsGroup = new ActionGroup("lotgd2.actionGroup.fightTemplate.cheats", "Cheats");
            $cheatsGroup->setActions([
                new Action(
                    scene: $scene,
                    title: "#! Gain 1000 experience",
                    parameters: ["op" => "cheat", "what" => "experience"],
                    reference: "lotgd2.action.fightTemplate.cheats.experience",
                ),
                new Action(
                    scene: $scene,
                    title: "#! Gain 1000 gold",
                    parameters: ["op" => "cheat", "what" => "gold"],
                    reference: "lotgd2.action.fightTemplate.cheats.gold",)
            ]);

            $stage->addActionGroup($cheatsGroup);
        }
    }

    private function restoreSpiritAction(): void
    {
        $health = $this->handlerRegistry->get(HealthHandler::class);
        if ($this->scene->getProperty('lots.location') === 'graveyard' && !$health->isAlive($this->character)) {
            $cost = $this->spiritRecoveryCost($health, $this->character);
            $support = (int) $this->character->getProperty(PoliticalWorldTemplate::FAVOUR, 0);
            if ($cost > 0 && $health->getExileTurns($this->character) > 0
                && $support >= $cost && $support < PoliticalWorldTemplate::COMEBACK_COST) {
                $this->character->setProperty(PoliticalWorldTemplate::FAVOUR, $support - $cost);
                $health->setSpirit($this->character, $health->getMaxSpirit($this->character));
                $this->stage->addParagraph(new Paragraph(id: 'lots.exile.restore',
                    text: "You get booked on a panel. Relevance restored for {$cost} Comeback Support. You’re still in political exile."));
            }
        }
        $this->defaultAction();
    }

    private function spiritRecoveryCost(HealthHandler $health, Character $character): int
    {
        $max = $health->getMaxSpirit($character);
        $missing = $max - $health->getSpirit($character);
        return $missing > 0 ? max(1, (int) round(10 * $missing / $max)) : 0;
    }

    /**
     * Returns a level modifier to get easier or more difficult battles
     * @return int<-1, 1>
     */
    public function getRandomLevelChange(): int
    {
        $level = 0;
        // The original code only modifies the level if e_rand(0,2)==1
        // With e_rand(), the two extremes are roughly half as likely as the others.
        // That would put e_rand(0, 2) as the same as a 50% chance.

        // Then, a level increment is done if e_rand(1,5)==1
        //  This is a 25% chance for 2, 3 and 4, and 12.5% for 1 and 5, making this effectively a 12.5% chance
        $level += $this->diceBag->chance(0.125, 4) ? 1 : 0;

        // At the same time, a negative level increment is done if e_rand(1,3)==1
        // This is a 50% chance for 2, and a 25% chance for 1 and 3, making this effectively a 25% chance
        $level -= $this->diceBag->chance(0.25, 4) ? 1 : 0;

        // There are 3 outcomes here:
        //  -  5.47% chance for a positive increase (P(plev) * (1-P(nlev))
        //  - 11.71% chance for a negative increase ((1-P(plev) * P(nlev))
        //  - 82.81% chance for no change (1 - P(plev) * (1-P(nlev) - (1-P(plev) * P(nlev))
        return $level;
    }

    public function onFightWon(SimpleStageParameterEvent $event, BattleState $battleState): void
    {
        if (!$battleState->exile) {
            $this->applyFightWin($event, $battleState);
            return;
        }
        $amount = $this->diceBag->pseudoBell(10, 15) + (int) round($event->character->level / 3);
        $event->character->setProperty(PoliticalWorldTemplate::FAVOUR,
            $event->character->getProperty(PoliticalWorldTemplate::FAVOUR, 0) + $amount);
        $event->stage->paragraphs = [new Paragraph(id: "lots.exile.win",
            text: "{{ result }} You gain {{ amount }} comeback support.",
            context: ["result" => $battleState->badGuy->kwargs["textDefeated"], "amount" => $amount])];
        // The battle renderer built navigation before awarding the support.
        if ($event->character->getProperty(PoliticalWorldTemplate::FAVOUR, 0) >= PoliticalWorldTemplate::COMEBACK_COST) {
            $this->addExileDestination($event, "resurrection");
        }
    }

    public function onFightLost(SimpleStageParameterEvent $event, BattleState $battleState): void
    {
        if ($battleState->exile) {
            $event->stage->paragraphs = [new Paragraph(id: "lots.exile.loss",
                text: $battleState->badGuy->kwargs["textLost"])];
            return;
        }
        $this->applyFightLoss($event, $battleState);
        if (($event->scene->properties["lots.location"] ?? null) === "forest") {
            $this->addExileDestination($event, "graveyard");
        }
    }

    private function addExileDestination(SimpleStageParameterEvent $event, string $key): void
    {
        foreach ($this->scenes->findByTag("lots." . $key) as $scene) {
            $event->stage->addAction(ActionGroup::EMPTY, new Action($scene, $scene->title));
        }
    }

    public function handleCheats(string $cheat): void
    {
        if ($cheat === "experience") {
            $this->handlerRegistry->get(StatsHandler::class)->addExperience($this->character, 1000);
        } elseif ($cheat === "gold") {
            $this->handlerRegistry->get(WealthHandler::class)->addGold($this->character, 1000);
        }
    }
}
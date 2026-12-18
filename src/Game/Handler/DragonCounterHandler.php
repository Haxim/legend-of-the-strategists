<?php
declare(strict_types=1);

namespace LotGD2\Game\Handler;

use LotGD2\Attribute\PropertyHandler;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Paragraph;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Stage\ActionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * @phpstan-type DragonPointChoice array{
 *     choice: string,
 *     age?: int,
 *     ...,
 * }
 */
#[PropertyHandler]
class DragonCounterHandler
{
    const string CounterPropertyName = "dragonCounter";
    const string ChoicePropertyName = "dragonCounterChoice";

    public function __construct(
        readonly private ?LoggerInterface $logger,
        readonly private ?DiceBagInterface $diceBag,
        readonly private ?Stopwatch $stopWatch,
        readonly private HealthHandler $health,
        readonly private StatsHandler $stats,
        private readonly ActionService $actionService,
    ) {
    }

    public function getDragonCounter(Character $character): int
    {
        return $character->getProperty(self::CounterPropertyName, 0) ?? 0;
    }

    public function setDragonCounter(Character $character, int $value): void
    {
        $this->logger?->debug("{$character->id}: Set dragon counter value to {$value}.");
        $character->setProperty(self::CounterPropertyName, $value);
    }

    public function incrementDragonCounter(Character $character): void
    {
        $this->logger?->debug("{$character->id}: Increment dragon counter by 1.");
        $character->setProperty(self::CounterPropertyName, $this->getDragonCounter($character) + 1);
    }

    /**
     * @return array<int, DragonPointChoice>
     */
    public function getChoices(Character $character): array
    {
        return $character->getProperty(self::ChoicePropertyName, []) ?? [];
    }

    /**
     * @param array<int, DragonPointChoice> $value
     */
    public function setChoices(Character $character, array $value): void
    {
        $character->setProperty(self::ChoicePropertyName, $value);
    }

    /**
     * @param Character $character
     * @param string $choice
     * @param array<string, mixed> $kwargs
     * @return $this
     */
    public function addChoice(Character $character, string $choice, array $kwargs = []): self
    {
        $this->logger?->debug("{$character->id}: Add DragonCounter choice {$choice}.", $kwargs);

        /** @var DragonPointChoice $newChoice */
        $newChoice = array_replace($kwargs, ["choice" => $choice]);
        $choices = $this->getChoices($character);
        $choices[] = $newChoice;
        $this->setChoices($character, $choices);

        return $this;
    }

    #[AsEventListener(event: NewDay::OnNewDayBefore, priority: 100)]
    public function onNewDayEvent(StageChangeEvent $event): void
    {
        $character = $event->character;
        $this->stopWatch?->start("lotgd2.DragonCounter.onNewDay");

        // Check if a dragon point was picked
        if (isset($event->action->parameters["dk"])
            && count($this->getChoices($character)) < $this->getDragonCounter($character)) {
            $success = false;

            switch ($event->action->parameters["dk"]) {
                case "health":
                    $this->health->addMaxHealth($character, 5);
                    $success = true;
                    break;

                case "ff":
                case "str":
                case "dex":
                case "con":
                case "int":
                case "wis":
                    $success = true;
                    break;
            }

            // Add the choice to the list of choices
            if ($success) {
                $this->addChoice($character, (string)$event->action->parameters["dk"]);
            }
        }

        // Now calculate how much dragon points are still left
        $dragonPointsLeft = $this->getDragonCounter($character) - count($this->getChoices($character));

        // If more than 0, change scene
        if ($dragonPointsLeft > 0) {
            // Not enough dragon points - we stop and give choices.
            $stage = $event->stage;

            $stage->title = "Legacy Points";

            $stage->paragraphs = [
                new Paragraph(
                    id: "lotgd.paragraph.DragonCounter.dragonPointsLeft",
                    text: <<<TXT
                        Every campaign victory earns one Legacy Point. Your advancement is permanent.
                        
                        You currently have {{ dragonPointsLeft }} unspent Legacy Points.
                        How do you wish to spend them?
                        TXT,
                    context: [
                        "dragonPointsLeft" => $dragonPointsLeft,
                    ]
                )
            ];

            $this->actionService->resetActionGroups($stage);

            $event->addAction(ActionGroup::EMPTY, new Action(
                title: "+5 maximum credibility",
                parameters: ["dk" => "health"],
                diceBag: $this->diceBag,
                reference: "lotgd2.action.DragonCounter.health",
            ));

            foreach ([
                "ff" => "+1 turn per news cycle",
                "str" => "+1 Strength",
                "dex" => "+1 Dexterity",
                "con" => "+1 Constitution",
                "int" => "+1 Intelligence",
                "wis" => "+1 Wisdom",
            ] as $choice => $label) {
                $event->addAction(ActionGroup::EMPTY, new Action(
                    title: $label, parameters: ["dk" => $choice], diceBag: $this->diceBag,
                    reference: "lots.legacy." . $choice,
                ));
            }

            // Do _not_ continue to render the new scene.
            $event->setStopRender();
        }

        // All done, rendering can continue
        $this->stopWatch?->stop("lotgd2.DragonCounter.onNewDay");
    }
}
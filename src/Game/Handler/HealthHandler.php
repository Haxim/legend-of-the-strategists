<?php
declare(strict_types=1);

namespace LotGD2\Game\Handler;

use LotGD2\Attribute\PropertyHandler;
use LotGD2\Entity\AlertParagraph;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Event\CharacterChangeEvent;
use LotGD2\Event\FormExtensionEvent;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Event\NewDayEvent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Scene\SceneTemplate\DragonTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use LotGD2\Game\Scene\SceneTemplate\TrainingTemplate;
use LotGD2\Twig\Component\Admin\GameSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

/**
 * @phpstan-import-type GameSettingsDataType from GameSettings
 */
#[PropertyHandler]
readonly class HealthHandler
{
    const string HealthPropertyName = 'health';
    const string MaxHealthPropertyName = 'maxHealth';
    const string Resurrections = "resurrections";
    const string Age = "age";
    const string Turns = "turns";
    public const int DefaultWildernessTurns = 15;
    public const int MissedDayWildernessBonus = 5;
    public const int ExileTurnLimit = 10;
    private const string ExileHealth = "lots.exileHealth";
    private const string ExileTurns = "lots.exileTurns";

    const string DefaultTurnsGameSetting = "lotgd2_gameSetting_defaultTurns";

    public function __construct(
        private GameStateService $gameStateService,
        private ?LoggerInterface $logger,
    ) {
    }

    public function getHealth(Character $character): int
    {
        return $character->getProperty(static::HealthPropertyName, $character->level * 10);
    }

    public function setHealth(Character $character, int $health): static
    {
        $this->logger?->debug("{$character->id}: health set to {$health} (was {$this->getHealth($character)}) before).");
        $character->setProperty(static::HealthPropertyName, $health);
        return $this;
    }

    /**
     * Increases the health of a Character by a given amount.
     *
     * If the health surpasses the character's max health, the health is limited to the maximum.
     * If the health is going into negative, the character's health is set to 0 instead.
     * @param int|null $health The amount to heal the character. If null is given, character is healed completely.
     * @return $this
     */
    public function heal(Character $character, ?int $health = null): static
    {
        if ($health === null) {
            $health = $this->getMaxHealth($character);
        }

        $this->logger?->debug("{$character->id}: healed by {$health}.");

        $character->setProperty(
            static::HealthPropertyName,
            min(
                $this->getMaxHealth($character),
                max(
                    $this->getHealth($character) + $health,
                    0
                )
            )
        );

        return $this;
    }

    public function getMaxHealth(Character $character): int
    {
        return $character->getProperty(static::MaxHealthPropertyName, $character->level * 10);
    }

    public function setMaxHealth(Character $character, int $maxHealth): static
    {
        $this->logger?->debug("{$character}: Max health set to {$maxHealth} (was {$this->getMaxHealth($character)}) before).");
        $character->setProperty(static::MaxHealthPropertyName, $maxHealth);
        return $this;
    }

    public function addMaxHealth(Character $character, int $maxHealth): static
    {
        $this->setMaxHealth($character, $this->getMaxHealth($character) + $maxHealth);
        return $this;
    }

    public function isAlive(Character $character): bool
    {
        return $this->getHealth($character) > 0;
    }

    public function getMaxSpirit(Character $character): int
    {
        return 50 + 10 * $character->level + 2 * max(0, (int) $character->getProperty(DragonCounterHandler::CounterPropertyName, 0));
    }

    public function getSpirit(Character $character): int
    {
        $max = $this->getMaxSpirit($character);
        return max(0, min($max, (int) $character->getProperty(self::ExileHealth, $max)));
    }

    public function setSpirit(Character $character, int $spirit): void
    {
        $character->setProperty(self::ExileHealth, max(0, min($this->getMaxSpirit($character), $spirit)));
    }

    public function getExileTurns(Character $character): int
    {
        return max(0, (int) $character->getProperty(self::ExileTurns, self::ExileTurnLimit));
    }

    public function spendExileTurn(Character $character): void
    {
        $character->setProperty(self::ExileTurns, max(0, $this->getExileTurns($character) - 1));
    }

    /** @return array{hp:int, max:int, turns:int, turnMax:int, support:int, supportMax:int}|null */
    public function getExileMeters(Stage $stage): ?array
    {
        $character = $stage->owner;
        if ($stage->scene?->getProperty('lots.location') !== 'graveyard' || $this->isAlive($character)) {
            return null;
        }

        return ['hp' => $this->getSpirit($character), 'max' => $this->getMaxSpirit($character),
            'turns' => $this->getExileTurns($character), 'turnMax' => self::ExileTurnLimit,
            'support' => (int) $character->getProperty(PoliticalWorldTemplate::FAVOUR, 0),
            'supportMax' => PoliticalWorldTemplate::COMEBACK_COST];
    }

    public function getResurrections(Character $character): int
    {
        return $character->getProperty(static::Resurrections, 0);
    }

    public function addResurrection(Character $character): self
    {
        $count = $this->getResurrections($character) + 1;
        $character->setProperty(self::Resurrections, $count);

        $this->logger?->debug("{$character->id}: resurrections incremented to {$count}.");
        return $this;
    }

    public function getAge(Character $character): int
    {
        return $character->getProperty(static::Age, 0);
    }

    public function addAge(Character $character): self
    {
        $character->setProperty(self::Age, $this->getAge($character) + 1);

        $this->logger?->debug("{$character->id}: age incremented to {$this->getTurns($character)}.");
        return $this;
    }

    public function getTurns(Character $character): int
    {
        return (int)(
                $character->getProperty(static::Turns)
                ?? $this->gameStateService->getSetting(self::DefaultTurnsGameSetting)
                ?? self::DefaultWildernessTurns
        );
    }

    public function setTurns(Character $character, ?int $turns = null): self
    {
        $turns = $turns ?? $this->getMaxTurns($character);

        // Prevent turns from getting less than 0
        $turns = max(0, $turns);

        $this->logger?->debug("{$character->id}: turns set to {$turns} (was {$this->getTurns($character)}) before).");

        $character->setProperty(static::Turns, $turns);
        return $this;
    }

    public function addTurns(Character $character, int $turns): self
    {
        $character->setProperty(self::Turns, $this->getTurns($character) + $turns);
        return $this;
    }

    public function decrementTurns(Character $character): self
    {
        $character->setProperty(static::Turns, $this->getTurns($character) - 1);
        return $this;
    }

    public function getMaxTurns(Character $character): int
    {
        return (int)($this->gameStateService->getSetting(self::DefaultTurnsGameSetting)
            ?? self::DefaultWildernessTurns) + count(array_filter($character->getProperty(DragonCounterHandler::ChoicePropertyName, []) ?? [],
                static fn (array $choice): bool => ($choice["choice"] ?? null) === "ff"));
    }

    #[AsEventListener(event: NewDay::OnNewDayAfter)]
    public function onNewDayEvent(StageChangeEvent $event): void
    {
        // Increase Age
        $this->addAge($event->character);

        $event->stage->addParagraph(new Paragraph(
            id: "lotgd.paragraph.Health.newDay.age",
            text: "You open your eyes to discover that a new day has been bestowed upon you. It is day number <l:highlight>{{ age }}</l:highlight>.",
            context: ["age" => $this->getAge($event->character)]
        ));

        $event->character->setProperty(self::ExileTurns, self::ExileTurnLimit);
        $event->character->setProperty(self::ExileHealth, null);

        // Reset turns
        $this->setTurns(character: $event->character);

        $event->stage->addParagraph(new AlertParagraph(
            id: "lotgd.paragraph.Health.newDay.turns",
            text: "Today, you have <l:highlight>{{ turns }} turns</l:highlight> available.",
            context: ["turns" => $this->getTurns($event->character)]
        ));

        if ($event instanceof NewDayEvent && $event->missedPreviousDay) {
            $this->addTurns($event->character, self::MissedDayWildernessBonus);
            $event->stage->addParagraph(new AlertParagraph(
                id: 'lots.newDay.personalTime',
                text: 'You took some personal time yesterday and return to the campaign feeling refreshed. You gain <l:highlight>{{ bonus }} extra Wilderness fights</l:highlight>.',
                context: ['bonus' => self::MissedDayWildernessBonus],
                color: 'light-green',
            ));
        }

        // Add a resurrection notice if the user was not alive prior to today
        if ($this->isAlive($event->character) === false) {
            $this->addResurrection($event->character);

            $event->stage->addParagraph(new AlertParagraph(
                id: "lotgd.paragraph.Health.newDay.resurrection",
                text: "You have made a political comeback. Comeback number <l:highlight>{{ resurrections }}</l:highlight>",
                context: ["resurrections" => $this->getResurrections($event->character)],
                color: "light-yellow",
            ));
        }

        // Restore health completely
        $this->heal(character: $event->character);

        $event->stage->addParagraph(new AlertParagraph(
            id: "lotgd.paragraph.Health.newDay.heal",
            text: "Your credibility was restored to {{ maxHealth }}.",
            context: ["maxHealth" => $this->getMaxHealth($event->character)],
            color: "dark-green",
        ));
    }

    #[AsEventListener(event: TrainingTemplate::OnCharacterLevelUp, priority: -100)]
    public function onCharacterLevelIncrease(CharacterChangeEvent $event): void
    {
        $deltaLevel = $event->character->level - $event->characterBefore->level;

        if ($deltaLevel > 0) {
            // If the character has not a health property set yet; adding 10 points will add these 10 points _twice_.
            //  Once indirectly, as getMaxHealth automatically scales with the characters level and will already have
            //   accounted for the level change.
            //  Once directly, by addMaxHealth.
            // Example: If the character turns 2, addMaxHealth will call getMaxHealth which will already return 20 max health.
            // We fix this now by setting the max health property to the level of the old character
            if ($event->character->getProperty(self::MaxHealthPropertyName) === null) {
                $this->setMaxHealth($event->character, $this->getMaxHealth($event->characterBefore));
            }

            $this->logger?->debug("{$event->character}: HealthHandler: OnCharacterLevelIncrease: DeltaLevel is $deltaLevel.");
            $this->addMaxHealth($event->character, $deltaLevel * 10);
            $this->heal($event->character, null);

            $event->stage->addParagraph(new AlertParagraph(
                id: "lotgd2.paragraph.healthHandler.levelUpAlert",
                text: "Your <l:highlight>maximum health</l:highlight> is now <l:highlight>{{ maxHealth }}</l:highlight>.",
                context: [
                    "maxHealth" => $this->getMaxHealth($event->character),
                ],
                color: "light-green",
            ));
        }
    }

    #[AsEventListener(event: DragonTemplate::OnCharacterReset)]
    public function onCharacterReset(CharacterChangeEvent $event): void
    {
        $deltaLevel = $event->characterBefore->level - $event->character->level;

        if ($deltaLevel > 0) {
            $deltaHealth = $deltaLevel * 10;
            $this->addMaxHealth($event->character, -$deltaHealth);
            $this->heal($event->character, -$deltaHealth);
        }
    }

    /**
     * @param FormExtensionEvent<GameSettingsDataType> $event
     * @return void
     */
    #[AsEventListener(event: GameSettings::FormExtensionEventName)]
    public function onGameSettingsFormExtension(FormExtensionEvent $event): void
    {
        $event->add(
            self::DefaultTurnsGameSetting, IntegerType::class, [
                "label" => "Default Number of Turns",
                "help" => "Number of turns a normal character should have per game day."
                    . " On top of that, extra points can get added depending on modules and other settings.",
                "constraints" => [
                    new Range(min: 1),
                    new NotBlank(),
                ],
                "data" => self::DefaultWildernessTurns,
            ]
        );
    }
}

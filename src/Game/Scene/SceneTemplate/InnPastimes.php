<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\Buff;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\BuffHandler;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBagInterface;

final readonly class InnPastimes
{
    private const int ELIXIR_COST = 2;
    private const int ELIXIR_CAP = 3;
    private const int APPLE_COST = 5;
    private const int APPLE_ROUNDS = 12;
    private const string ELIXIR_CAMPAIGN = 'lots.chesterElixirCampaign';
    private const string ELIXIR_COUNT = 'lots.chesterElixirCount';
    private const string APPLE_CYCLE = 'lots.chesterAppleCycle';
    private const string STORY_CYCLE = 'lots.chesterStoryCycle';
    private const array ELIXIRS = [
        'elixir-attack' => ['Talking Point', '+1 attack'],
        'elixir-defense' => ['No Comment', '+1 defense'],
        'elixir-health' => ['Damage Control', '+1 max credibility'],
    ];

    public function __construct(
        private WealthHandler $wealth,
        private HealthHandler $health,
        private StatsHandler $stats,
        private BuffHandler $buffs,
        private DiceBagInterface $dice,
    ) {
    }

    public function render(Stage $stage, Character $character, ?string $operation): void
    {
        $this->offer($stage, 'Chester’s special drinks', 'elixirs');
        $this->offer($stage, 'Fundraiser apple bobbing', 'apple-bobbing');
        $this->offer($stage, 'Ask for an old campaign story', 'campaign-story');

        if ($operation === 'elixirs') {
            $unavailable = $this->elixirUnavailable($character);
            $this->describe($stage, $unavailable
                ?? 'Chester lifts three bottles. “Two Political Capital. One permanent point. Pick one.”'
                    . ' You can order once per campaign, up to three times per character.');
            if ($unavailable === null) {
                foreach (self::ELIXIRS as $operation => [$name, $effect]) {
                    $this->offer($stage, sprintf('%s (%s, %d Capital)', $name, $effect, self::ELIXIR_COST), $operation);
                }
            }
        } elseif ($operation !== null && isset(self::ELIXIRS[$operation])) {
            $this->buyElixir($stage, $character, $operation);
        } elseif ($operation === 'apple-bobbing') {
            $unavailable = $this->appleUnavailable($character);
            $this->describe($stage, $unavailable
                ?? '“No buttons to press on this one.” Chester points to a barrel by the fundraiser table.'
                    . ' It costs 5 money. One apple in ten gives +10% defense, one in ten gives −10%,'
                    . ' and the rest do nothing. Effects last up to 12 combat rounds or until the next news cycle.');
            if ($unavailable === null) {
                $this->offer($stage, 'Bob for an apple (5 money)', 'bob-apple');
            }
        } elseif ($operation === 'bob-apple') {
            $this->bobForApple($stage, $character);
        } elseif ($operation === 'campaign-story') {
            $this->tellCampaignStory($stage, $character);
        }
    }

    private function tellCampaignStory(Stage $stage, Character $character): void
    {
        if (!$this->health->isAlive($character)) {
            $this->describe($stage, 'Chester looks you over. “Let’s get you out of exile before we start on old campaigns.”');
            return;
        }

        $cycle = $this->newsCycle($character);
        if ($character->getProperty(self::STORY_CYCLE) === $cycle) {
            $this->describe($stage, '“I already told you one. If you weren’t listening, you’re ready for management.”');
            return;
        }

        $character->setProperty(self::STORY_CYCLE, $cycle);
        $roll = $this->dice->throw(4);
        $story = match ($roll) {
            1 => 'Chester pulls a brown Zune from under the bar. “Yes, it works. Three exclusives a year. I signed the thing.” The lost episode finally loads. Somewhere in the middle, between two answers to Zain’s last question, you hear a useful canvassing shortcut.',
            2 => '“Corey once got called by a pollster and started workshopping the questions with them. You can just answer the phone, you know. No rule against it.”',
            3 => '“Zain said he had one more question. It had three parts. Second part had a follow-up. I closed the till during the third.”',
            default => '“Holiday Spectacular. Supposedly presented by Flair. They weren’t paying us, so I don’t know why they got that many reads.”',
        };

        if ($roll === 1 && $this->health->getTurns($character) < $this->health->getMaxTurns($character)) {
            $this->health->addTurns($character, 1);
            $story .= ' Chester points out the shortcut. You gain one turn.';
        }
        $this->describe($stage, $story);
    }

    private function elixirUnavailable(Character $character): ?string
    {
        if (!$this->health->isAlive($character)) {
            return 'Chester puts the bottles away. “Come back when you’ve made your comeback.”';
        }

        if ((int) $character->getProperty(self::ELIXIR_COUNT, 0) >= self::ELIXIR_CAP) {
            return 'Chester shakes his head. “Three’s the limit. You’re at three.”';
        }

        if ($character->getProperty(self::ELIXIR_CAMPAIGN) === $this->campaign($character)) {
            return 'Chester taps the ledger. “You already had one this campaign.”';
        }

        if ($this->wealth->getGems($character) < self::ELIXIR_COST) {
            return '“Two Political Capital. I don’t run a tab.”';
        }

        return null;
    }

    private function buyElixir(Stage $stage, Character $character, string $operation): void
    {
        if (($unavailable = $this->elixirUnavailable($character)) !== null) {
            $this->describe($stage, $unavailable);
            return;
        }

        match ($operation) {
            'elixir-attack' => $this->stats->addAttack($character, 1),
            'elixir-defense' => $this->stats->addDefense($character, 1),
            'elixir-health' => $this->health->addMaxHealth($character, 1),
        };
        $this->wealth->addGems($character, -self::ELIXIR_COST);
        $character->setProperty(self::ELIXIR_CAMPAIGN, $this->campaign($character));
        $character->setProperty(self::ELIXIR_COUNT, (int) $character->getProperty(self::ELIXIR_COUNT, 0) + 1);
        [$name, $effect] = self::ELIXIRS[$operation];
        $this->describe($stage, sprintf('Chester pours a %s. “I kept the receipt.” You gain %s. You spent %d Political Capital.',
            $name, $effect, self::ELIXIR_COST));
    }

    private function appleUnavailable(Character $character): ?string
    {
        if (!$this->health->isAlive($character)) {
            return 'Chester covers the barrel. “Come back when you’ve made your comeback.”';
        }

        if ($character->getProperty(self::APPLE_CYCLE) === $this->newsCycle($character)) {
            return '“Once per news cycle. Yes, I’m counting.”';
        }

        if ($this->wealth->getGold($character) < self::APPLE_COST) {
            return '“It’s five money. That’s what the sign says.”';
        }

        return null;
    }

    private function bobForApple(Stage $stage, Character $character): void
    {
        if (($unavailable = $this->appleUnavailable($character)) !== null) {
            $this->describe($stage, $unavailable);
            return;
        }

        $roll = $this->dice->throw(10);
        $this->wealth->removeGold($character, self::APPLE_COST);
        $character->setProperty(self::APPLE_CYCLE, $this->newsCycle($character));
        if ($roll !== 1 && $roll !== 10) {
            $this->describe($stage, 'You come up with a regular apple. Chester looks at it. “Local produce.” No combat effect.');
            return;
        }

        $good = $roll === 1;
        $this->buffs->addBuff($character, new Buff(
            id: 'lots.inn.fundraiserApple',
            name: $good ? 'Blue Ribbon Apple' : 'Sour Apple',
            activatesAt: Buff::ACTIVATES_ON_DEFENSE_TURN,
            rounds: self::APPLE_ROUNDS,
            startMessage: $good ? 'The blue-ribbon apple steadies your defense.' : 'The sour apple throws off your defense.',
            expiresOnNewDay: true,
            expiresAfterBattle: false,
            goodGuyDefenseModifier: $good ? 1.1 : 0.9,
        ));
        $this->describe($stage, $good
            ? 'You bring up a blue-ribbon apple. “The judges were right. For once.” +10% defense for up to 12 combat rounds.'
            : 'The apple tastes like a bad endorsement. “You picked it.” −10% defense for up to 12 combat rounds.');
    }

    private function campaign(Character $character): int
    {
        return (int) $character->getProperty(DragonCounterHandler::CounterPropertyName, 0);
    }

    private function newsCycle(Character $character): int
    {
        return (int) $character->getProperty(NewDay::LastNewDayProperty, 0);
    }

    private function offer(Stage $stage, string $label, string $operation): void
    {
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, $label, ['hospitality' => $operation]));
    }

    private function describe(Stage $stage, string $text): void
    {
        $stage->addParagraph(new Paragraph(id: 'lots.inn.pastime', text: $text));
    }
}

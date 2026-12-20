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
    private const int DINNER_COST = 5;
    private const int DINNER_ROUNDS = 12;
    private const string ELIXIR_CAMPAIGN = 'lots.chesterElixirCampaign';
    // Keep the original key and buff ID so a switch in theme does not grant a second play.
    private const string DINNER_CYCLE = 'lots.chesterAppleCycle';
    private const string STORY_CYCLE = 'lots.chesterStoryCycle';
    private const string LAST_STORY = 'lots.chesterLastStory';
    private const array STORIES = [
        'Chester pulls a brown Zune from under the bar. “Yes, it works. Three exclusives a year. I signed the thing.” He lets you hear the bit about planning a canvass route.',
        '“Corey once got called by a pollster and started workshopping the questions with them. You can just answer the phone, you know. No rule against it.”',
        '“Zain said he had one more question. It had three parts. Second part had a follow-up. I closed the till during the third.”',
        '“Holiday Spectacular. Supposedly presented by Flair. They weren’t paying us, so I don’t know why they got that many reads.”',
        '“My goddaughter Annalise got handed a statement with six apologies in it. First thing she asked was what we were apologizing for. Took us longer to answer that than it took her to fix the statement.”',
        '“We booked a room for sixty. Forty people said yes. Six showed up. Put the six chairs in one row next time. At least you’ll have a front row.”',
        '“We sent two teams down the same street. First team got a promise to vote. Second team got asked if we knew how to read a map. Fair question.”',
        '“We had a sign crew, a ladder and no signs. The signs were in the candidate’s car. The candidate was at a debate. We put the ladder back.”',
        '“The speaking notes said pause for applause. Nobody applauded, so the candidate read that bit out loud. They applauded then.”',
        '“Somebody printed the old phone number on the literature. Nice woman answered it for three weeks. We sent her flowers. Should’ve sent her a cheque.”',
    ];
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
        $this->offer($stage, 'Leader’s fundraising dinner', 'leader-dinner');
        $this->offer($stage, 'Ask for an old campaign story', 'campaign-story');

        if ($operation === 'elixirs') {
            $unavailable = $this->elixirUnavailable($character);
            $this->describe($stage, $unavailable
                ?? 'Chester lifts three bottles. “Two Political Capital. One permanent point. Pick one.”'
                    . ' You can order once per campaign.');
            if ($unavailable === null) {
                foreach (self::ELIXIRS as $operation => [$name, $effect]) {
                    $this->offer($stage, sprintf('%s (%s, %d Capital)', $name, $effect, self::ELIXIR_COST), $operation);
                }
            }
        } elseif ($operation !== null && isset(self::ELIXIRS[$operation])) {
            $this->buyElixir($stage, $character, $operation);
        } elseif ($operation === 'leader-dinner') {
            $unavailable = $this->dinnerUnavailable($character);
            $this->describe($stage, $unavailable
                ?? 'Chester has tickets for the leader’s fundraising dinner. Five Money a plate.'
                    . ' The seating chart is a gamble: a 10% chance of useful advice (+10% defence),'
                    . ' a 10% chance of bad advice (−10% defence), otherwise no effect.'
                    . ' Advice lasts up to 12 combat rounds or until the next news cycle.');
            if ($unavailable === null) {
                $this->offer($stage, 'Buy a dinner ticket (5 money)', 'pay-for-dinner');
            }
        } elseif ($operation === 'pay-for-dinner') {
            $this->attendDinner($stage, $character);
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
        $firstStory = $character->getProperty(self::STORY_CYCLE) !== $cycle;
        $character->setProperty(self::STORY_CYCLE, $cycle);
        $bonusStory = $firstStory && $this->dice->throw(4) === 1;
        $last = $character->getProperty(self::LAST_STORY);
        if ($bonusStory) {
            $index = 0;
        } else {
            $available = array_values(array_filter(array_keys(self::STORIES),
                static fn (int $index): bool => $index !== $last && (!$firstStory || $index !== 0)));
            $index = $available[$this->dice->throw(count($available)) - 1];
        }
        $character->setProperty(self::LAST_STORY, $index);
        $story = self::STORIES[$index];

        if ($bonusStory && $this->health->getTurns($character) < $this->health->getMaxTurns($character)) {
            $this->health->addTurns($character, 1);
            $story .= ' You gain one turn.';
        }
        $this->describe($stage, $story);
    }

    private function elixirUnavailable(Character $character): ?string
    {
        if (!$this->health->isAlive($character)) {
            return 'Chester puts the bottles away. “Come back when you’ve made your comeback.”';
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
        [$name, $effect] = self::ELIXIRS[$operation];
        $this->describe($stage, sprintf('Chester pours a %s. “I kept the receipt.” You gain %s. You spent %d Political Capital.',
            $name, $effect, self::ELIXIR_COST));
    }

    private function dinnerUnavailable(Character $character): ?string
    {
        if (!$this->health->isAlive($character)) {
            return 'Chester puts the tickets away. “Come back when you’ve made your comeback.”';
        }

        if ($character->getProperty(self::DINNER_CYCLE) === $this->newsCycle($character)) {
            return '“Once per news cycle. Yes, I’m counting.”';
        }

        if ($this->wealth->getGold($character) < self::DINNER_COST) {
            return '“It’s five money. That’s what the sign says.”';
        }

        return null;
    }

    private function attendDinner(Stage $stage, Character $character): void
    {
        if (($unavailable = $this->dinnerUnavailable($character)) !== null) {
            $this->describe($stage, $unavailable);
            return;
        }

        $roll = $this->dice->throw(10);
        $this->wealth->removeGold($character, self::DINNER_COST);
        $character->setProperty(self::DINNER_CYCLE, $this->newsCycle($character));
        if ($roll !== 1 && $roll !== 10) {
            $this->describe($stage, 'You get chicken and a speech about the importance of showing up. The person beside you also gives a speech about the importance of showing up. No combat effect.');
            return;
        }

        $good = $roll === 1;
        $this->buffs->addBuff($character, new Buff(
            id: 'lots.inn.fundraiserApple',
            name: $good ? 'Good Advice at Dinner' : 'Bad Advice at Dinner',
            activatesAt: Buff::ACTIVATES_ON_DEFENSE_TURN,
            rounds: self::DINNER_ROUNDS,
            startMessage: $good ? 'You remember the useful advice from dinner.' : 'The bad advice from dinner throws you off your game.',
            expiresOnNewDay: true,
            expiresAfterBattle: false,
            goodGuyDefenseModifier: $good ? 1.1 : 0.9,
        ));
        $this->describe($stage, $good
            ? 'You’re seated beside a former press secretary. They tell you how to spot the loaded question before you answer it. +10% defence for up to 12 combat rounds.'
            : 'You sit beside someone who insists the trick is to answer before the question is finished. Unfortunately, you take notes. −10% defence for up to 12 combat rounds.');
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

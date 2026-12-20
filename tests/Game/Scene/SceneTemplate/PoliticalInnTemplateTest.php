<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\ExpressionService;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\BuffHandler;
use LotGD2\Game\Handler\CharmHandler;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneTemplate\InnPastimes;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Stage\ActionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(PoliticalInnTemplate::class)]
#[CoversClass(InnPastimes::class)]
final class PoliticalInnTemplateTest extends TestCase
{
    private Character $character;
    private CampaignContent $content;
    private PoliticalInnTemplate $inn;
    private WealthHandler $wealth;
    private HealthHandler $health;
    private StatsHandler $stats;
    private BuffHandler $buffs;
    private int $dinnerRoll = 5;
    private int $storyRoll = 3;

    protected function setUp(): void
    {
        $dice = new DiceBag();
        $this->content = new CampaignContent(new HandlerRegistry(), $dice);
        $this->character = new Character(name: 'Player', level: 1);
        $logger = new NullLogger();
        $gameState = $this->createStub(GameStateService::class);
        $this->wealth = new WealthHandler($gameState, $logger);
        $this->health = new HealthHandler($gameState, $logger);
        $this->stats = new StatsHandler($logger, $this->createStub(EquipmentHandler::class));
        $this->buffs = new BuffHandler($logger, $dice, $this->createStub(ExpressionService::class));
        $pastimeDice = $this->createStub(DiceBagInterface::class);
        $pastimeDice->method('throw')->willReturnCallback(fn (int $max) => $max === 4 ? $this->storyRoll : $this->dinnerRoll);
        $pastimes = new InnPastimes($this->wealth, $this->health, $this->stats, $this->buffs, $pastimeDice);
        $this->inn = new PoliticalInnTemplate($this->content, new CharmHandler($logger), $this->wealth, $dice, $pastimes, new ActionService());
    }

    public function testOpeningAndChesterActionsUseDistinctCopyOnAnExistingScene(): void
    {
        $entry = $this->visit();
        self::assertStringContainsString('Zune charging behind the bar', $entry->paragraphs[Stage::SceneText]->text);
        self::assertSame(PoliticalInnTemplate::VERSION, $entry->getProperty('lots.innVersion'));
        self::assertStringContainsString('I kept the invoice', $this->visit('chester')->paragraphs['lots.inn.chester']->text);
        self::assertContains('Talk to Chester', $this->labels($entry));
    }

    public function testTalkShopLetsPlayersAskThreeDistinctQuestionsWithoutSpendingResources(): void
    {
        $this->wealth->setGold($this->character, 20);
        $this->wealth->setGems($this->character, 3);
        $this->health->setTurns($this->character, 5);
        $menu = $this->visit('socialize');
        self::assertStringContainsString('What are you trying to do?', $menu->paragraphs['lots.inn.chester']->text);

        $topics = [
            'shop-training' => ['How do I level up?', 'Campaign Training'],
            'shop-capital' => ['What’s Political Capital good for?', 'one permanent point'],
            'shop-sleep' => ['Where should I sleep?', 'The field is free'],
        ];
        foreach ($topics as $operation => [$label, $detail]) {
            self::assertContains($label, $this->labels($menu));
            $answer = $this->visit($operation);
            self::assertStringContainsString($detail, $answer->paragraphs['lots.inn.chester']->text);
            self::assertNotContains($label, $this->labels($answer));
            self::assertCount(3, $this->labels($answer));
            self::assertContains('Back to the bar', $this->labels($answer));
            self::assertTrue(PoliticalInnTemplate::isTalkingShop($answer));
            self::assertNotContains('Ask for an old campaign story', $this->labels($answer));
        }

        self::assertCount(4, $this->labels($menu));
        self::assertTrue(PoliticalInnTemplate::isTalkingShop($menu));
        $bar = $this->visit('back-to-bar');
        self::assertFalse(PoliticalInnTemplate::isTalkingShop($bar));
        self::assertContains('Ask for an old campaign story', $this->labels($bar));
        self::assertContains('Rent a room', $this->labels($bar));
        self::assertSame(20, $this->wealth->getGold($this->character));
        self::assertSame(3, $this->wealth->getGems($this->character));
        self::assertSame(5, $this->health->getTurns($this->character));
    }

    public function testAnnaliseStillOffersTheFourNetworkingChoices(): void
    {
        $stage = $this->visit('annalise');
        self::assertStringContainsString('what happened at the meeting?', $stage->paragraphs['lots.inn.annalise']->text);
        foreach ($this->content->table('world.json')['hospitality']['dialogue']['actions'] as $choice) {
            self::assertContains($choice['label'], $this->labels($stage));
        }
    }

    public function testRoomKeepsPriceAndOnlyChargesOnce(): void
    {
        $this->wealth->setGold($this->character, 0);
        self::assertStringContainsString('10 money', $this->visit('room')->paragraphs['lots.inn.room']->text);
        $this->wealth->setGold($this->character, 20);
        self::assertContains('Pay 10 money', $this->labels($this->visit('room')));
        self::assertStringContainsString('The door sticks', $this->visit('pay-room')->paragraphs['lots.inn.room']->text);
        $this->visit('pay-room');
        self::assertSame(10, $this->wealth->getGold($this->character));
    }

    public function testElixirsChargeTwoCapitalAndRespectCampaignAndLifetimeLimits(): void
    {
        self::assertContains('Chester’s special drinks', $this->labels($this->visit()));
        self::assertStringContainsString('Two Political Capital', $this->pastime('elixirs'));
        $this->visit('elixir-attack');
        self::assertSame(1, $this->stats->getAttack($this->character));

        $this->wealth->setGems($this->character, 10);
        self::assertContains('Talking Point (+1 attack, 2 Capital)', $this->labels($this->visit('elixirs')));
        $this->visit('elixir-attack');
        self::assertSame(2, $this->stats->getAttack($this->character));
        self::assertSame(8, $this->wealth->getGems($this->character));

        self::assertStringContainsString('already had one', $this->pastime('elixir-defense'));
        self::assertSame(1, $this->stats->getDefense($this->character));
        self::assertSame(8, $this->wealth->getGems($this->character));

        $this->character->setProperty(DragonCounterHandler::CounterPropertyName, 1);
        $this->visit('elixir-defense');
        self::assertSame(2, $this->stats->getDefense($this->character));
        $this->character->setProperty(DragonCounterHandler::CounterPropertyName, 2);
        $this->visit('elixir-health');
        self::assertSame(11, $this->health->getMaxHealth($this->character));
        self::assertSame(4, $this->wealth->getGems($this->character));

        $this->character->setProperty(DragonCounterHandler::CounterPropertyName, 3);
        self::assertStringContainsString('Three’s the limit', $this->pastime('elixir-health'));
        self::assertSame(11, $this->health->getMaxHealth($this->character));
        self::assertSame(4, $this->wealth->getGems($this->character));
    }

    #[DataProvider('dinnerOutcomes')]
    public function testDinnerOutcomeCostsOnlyGoldAndUsesANativeTemporaryBuff(int $roll, ?float $defense): void
    {
        $this->dinnerRoll = $roll;
        $this->wealth->setGold($this->character, 10);
        $this->wealth->setGems($this->character, 3);
        $menu = $this->visit('leader-dinner');
        self::assertContains('Buy a dinner ticket (5 money)', $this->labels($menu));
        self::assertStringContainsString('Five Money a plate', $menu->paragraphs['lots.inn.pastime']->text);
        $this->visit('pay-for-dinner');
        self::assertSame(5, $this->wealth->getGold($this->character));
        self::assertSame(3, $this->wealth->getGems($this->character));
        $buffs = $this->buffs->getBuffs($this->character);
        if ($defense === null) {
            self::assertSame([], $buffs);
        } else {
            self::assertCount(1, $buffs);
            self::assertSame($defense, $buffs[0]->goodGuyDefenseModifier);
            self::assertSame(12, $buffs[0]->rounds);
            self::assertTrue($buffs[0]->expiresOnNewDay);
            self::assertFalse($buffs[0]->expiresAfterBattle);
        }

        self::assertStringContainsString('Once per news cycle', $this->pastime('pay-for-dinner'));
        self::assertSame(5, $this->wealth->getGold($this->character));

        $this->character->setProperty(NewDay::LastNewDayProperty, 1);
        self::assertContains('Buy a dinner ticket (5 money)', $this->labels($this->visit('leader-dinner')));
    }

    public static function dinnerOutcomes(): iterable
    {
        yield 'useful advice' => [1, 1.1];
        yield 'just dinner' => [5, null];
        yield 'bad advice' => [10, 0.9];
    }

    public function testUnfundedDinnerChoiceDoesNotChargeOrGrantABuff(): void
    {
        $this->dinnerRoll = 1;
        $this->wealth->setGold($this->character, 4);
        self::assertNotContains('Buy a dinner ticket (5 money)', $this->labels($this->visit('leader-dinner')));
        $this->visit('pay-for-dinner');
        self::assertSame(4, $this->wealth->getGold($this->character));
        self::assertSame([], $this->buffs->getBuffs($this->character));
    }

    public function testChesterStoryTurnIsFreeAndCanOnlyBeEarnedOncePerNewsCycle(): void
    {
        $this->storyRoll = 1;
        $this->health->setTurns($this->character, 9);
        $this->wealth->setGold($this->character, 5);
        self::assertContains('Ask for an old campaign story', $this->labels($this->visit()));
        $story = $this->pastime('campaign-story');
        self::assertStringContainsString('Three exclusives a year', $story);
        self::assertStringContainsString('gain one turn', $story);
        self::assertSame(10, $this->health->getTurns($this->character));
        self::assertSame(5, $this->wealth->getGold($this->character));
        self::assertStringContainsString('already told you one', $this->pastime('campaign-story'));
        self::assertSame(10, $this->health->getTurns($this->character));

        $this->character->setProperty(NewDay::LastNewDayProperty, 1);
        $this->storyRoll = 3;
        self::assertStringContainsString('It had three parts', $this->pastime('campaign-story'));
        self::assertSame(10, $this->health->getTurns($this->character));

        $this->storyRoll = 1;
        $this->character->setProperty(NewDay::LastNewDayProperty, 2);
        $max = $this->health->getMaxTurns($this->character);
        $this->health->setTurns($this->character, $max);
        self::assertStringNotContainsString('gain one turn', $this->pastime('campaign-story'));
        self::assertSame($max, $this->health->getTurns($this->character));
    }

    private function pastime(string $operation): string
    {
        return $this->visit($operation)->paragraphs['lots.inn.pastime']->text;
    }

    private function visit(?string $operation = null): Stage
    {
        $location = array_find($this->content->table('world.json')['locations'],
            static fn (array $row): bool => $row['upstream_key'] === 'inn');
        $scene = new Scene(title: $location['name'], templateConfig: ['lots.actions' => $location['actions']]);
        $scene->setProperty('lots.location', 'inn');
        $stage = new Stage(owner: $this->character, scene: $scene);
        $stage->addParagraph(new Paragraph(id: Stage::SceneText, text: 'Old copy stored in the database.'));
        (new ActionService())->resetActionGroups($stage);
        $stage->addAction(ActionGroup::EMPTY, new Action(title: 'Return to the Political District'));
        $this->inn->setSceneChangeParameter($stage,
            new Action($scene, parameters: $operation === null ? [] : ['hospitality' => $operation]), $scene);
        $this->inn->onSceneChange();

        return $stage;
    }

    private function labels(Stage $stage): array
    {
        return array_map(static fn (Action $action): ?string => $action->title,
            $stage->actionGroups[ActionGroup::EMPTY]->getActions());
    }
}

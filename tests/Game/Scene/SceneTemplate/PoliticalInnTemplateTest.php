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
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneTemplate\LeahAdvice;
use LotGD2\Game\Scene\SceneTemplate\InnPastimes;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\SceneRepository;
use LotGD2\Security\PatronRoomAccess;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use LotGD2\Entity\Mapped\User;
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
    private int $storyIndex = 2;
    private bool $patron = false;

    protected function setUp(): void
    {
        $dice = new DiceBag();
        $handlers = new HandlerRegistry();
        $legacy = $this->createStub(DragonCounterHandler::class);
        $legacy->method('getDragonCounter')->willReturn(0);
        $handlers->addHandler(DragonCounterHandler::class, $legacy);
        $this->content = new CampaignContent($handlers, $dice);
        $this->character = new Character(name: 'Player', level: 1);
        $this->character->setProperty(NewDay::LastNewDayProperty, 21600);
        $logger = new NullLogger();
        $gameState = $this->createStub(GameStateService::class);
        $this->wealth = new WealthHandler($gameState, $logger);
        $this->health = new HealthHandler($gameState, $logger);
        $equipment = new EquipmentHandler($logger);
        $this->stats = new StatsHandler($logger, $equipment);
        $this->buffs = new BuffHandler($logger, $dice, $this->createStub(ExpressionService::class));
        $pastimeDice = $this->createStub(DiceBagInterface::class);
        $pastimeDice->method('throw')->willReturnCallback(fn (int $max) => match ($max) { 4 => $this->storyRoll, 10 => $this->dinnerRoll, default => $this->storyIndex });
        $pastimes = new InnPastimes($this->wealth, $this->health, $this->stats, $this->buffs, $pastimeDice, new NewDay($logger, new ActionService(), new EventDispatcher()));
        $scenes = $this->createStub(SceneRepository::class);
        $scenes->method('findByTag')->willReturnCallback(static function (string $tag): array {
            $key = substr($tag, strlen('lots.'));
            $scene = new Scene(title: 'Saved scene');
            $scene->setProperty('lots.location', $key);
            (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 42);
            return [$scene];
        });
        $advice = new LeahAdvice($this->content, $this->health, $this->stats, $equipment, $this->wealth, $scenes);
        $http = new MockHttpClient(fn () => new MockResponse(json_encode(['allowed' => $this->patron])));
        $access = new PatronRoomAccess($http, 'http://discord:9797', 'test-secret');
        $this->inn = new PoliticalInnTemplate($this->content, $this->wealth, $pastimes, new ActionService(), $advice, $access);
    }

    public function testOpeningAndChesterActionsUseDistinctCopyOnAnExistingScene(): void
    {
        $entry = $this->visit();
        self::assertStringStartsWith('Chester’s is the local political watering hole', $entry->paragraphs[Stage::SceneText]->text);
        self::assertStringContainsString('Zune charging behind the bar', $entry->paragraphs[Stage::SceneText]->text);
        self::assertSame(PoliticalInnTemplate::VERSION, $entry->getProperty('lots.innVersion'));
        self::assertStringContainsString('I kept the invoice', $this->visit('chester')->paragraphs['lots.inn.chester']->text);
        self::assertContains('Talk to Chester', $this->labels($entry));
    }

    public function testChesterServicesAreOnlyInHisSubmenu(): void
    {
        $entry = $this->visit();
        self::assertSame(['Return to the Public Square', 'Talk to Chester',
            'Ask Leah about your next move', 'Patreon Back Room'], array_values($this->labels($entry)));
        self::assertFalse(PoliticalInnTemplate::isChesterMenu($entry));

        $chester = $this->visit('chester');
        self::assertTrue(PoliticalInnTemplate::isChesterMenu($chester));
        self::assertSame(['Back to the bar', 'Talk shop', 'Rent a room', 'Chester’s special drinks',
            'Leader’s fundraising dinner', 'Ask for an old campaign story'], array_values($this->labels($chester)));
        foreach (['room', 'elixirs', 'leader-dinner', 'campaign-story'] as $operation) {
            $stage = $this->visit($operation);
            self::assertTrue(PoliticalInnTemplate::isChesterMenu($stage));
            self::assertContains('Back to the bar', $this->labels($stage));
            self::assertNotContains('Ask Leah about your next move', $this->labels($stage));
            self::assertNotContains('Patreon Back Room', $this->labels($stage));
        }
        self::assertSame(array_values($this->labels($entry)), array_values($this->labels($this->visit('back-to-bar'))));
        self::assertFalse(PoliticalInnTemplate::isChesterMenu($this->visit('leah')));
    }

    public function testEntranceDescriptionIsOmittedFromEveryConversationAndPurchaseResponse(): void
    {
        $this->wealth->setGold($this->character, 50);
        $this->wealth->setGems($this->character, 4);
        self::assertArrayHasKey(Stage::SceneText, $this->visit()->paragraphs);
        foreach (['chester', 'leah', 'socialize', 'shop-training', 'shop-capital', 'shop-sleep',
            'room', 'pay-room', 'elixirs', 'elixir-attack', 'leader-dinner', 'pay-for-dinner',
            'campaign-story', 'patron-room'] as $operation) {
            $stage = $this->visit($operation);
            self::assertArrayNotHasKey(Stage::SceneText, $stage->paragraphs, $operation);
            self::assertNotEmpty($stage->paragraphs, $operation . ' still includes its actual response');
        }
        self::assertStringContainsString('Zune charging behind the bar',
            $this->visit('back-to-bar')->paragraphs[Stage::SceneText]->text);
    }

    public function testOnlyVerifiedMembersEnterTheBackRoomAndCanReturnToTheBar(): void
    {
        self::assertContains('Patreon Back Room', $this->labels($this->visit()));
        $denied = $this->visit('patron-room');
        self::assertFalse(PatronRoomAccess::isInside($denied));
        self::assertStringContainsString('assigned role', $denied->paragraphs['lots.inn.patron']->text);

        $this->patron = true;
        $this->character->account = (new User())->setDiscordId('123456789123456789');
        $entered = $this->visit('patron-room');
        self::assertTrue(PatronRoomAccess::isInside($entered));
        self::assertSame('Patreon Back Room', $entered->title);
        self::assertSame(['Back to the bar'], array_values($this->labels($entered)));
        $bar = $this->visit('back-to-bar');
        self::assertFalse(PatronRoomAccess::isInside($bar));
        self::assertContains('Talk to Chester', $this->labels($bar));
        self::assertNotContains('Talk shop', $this->labels($bar));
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
            self::assertContains('Back to Chester', $this->labels($answer));
            self::assertTrue(PoliticalInnTemplate::isTalkingShop($answer));
            self::assertNotContains('Ask for an old campaign story', $this->labels($answer));
        }

        self::assertCount(4, $this->labels($menu));
        self::assertTrue(PoliticalInnTemplate::isTalkingShop($menu));
        $bar = $this->visit('back-to-bar');
        self::assertFalse(PoliticalInnTemplate::isTalkingShop($bar));
        self::assertNotContains('Ask for an old campaign story', $this->labels($bar));
        self::assertNotContains('Rent a room', $this->labels($bar));
        self::assertSame(20, $this->wealth->getGold($this->character));
        self::assertSame(3, $this->wealth->getGems($this->character));
        self::assertSame(5, $this->health->getTurns($this->character));
    }

    #[DataProvider('adviceScenarios')]
    public function testLeahRecommendsAnExistingSceneWithoutChangingStats(
        int $hp, int $xp, int $turns, int $money, ?string $route, string $detail, int $level = 1,
    ): void {
        $this->character->level = $level;
        $this->health->setHealth($this->character, $hp);
        $this->stats->setExperience($this->character, $xp);
        $this->health->setTurns($this->character, $turns);
        $this->wealth->setGold($this->character, $money);
        $this->character->setProperty('charm', 4);
        self::assertContains('Ask Leah about your next move', $this->labels($this->visit()));
        $stage = $this->visit('leah');
        self::assertStringContainsString($detail, $stage->paragraphs['lots.inn.leah']->text);
        $routes = array_values(array_filter($stage->actionGroups[ActionGroup::EMPTY]->getActions(),
            static fn (Action $action): bool => str_starts_with($action->reference ?? '', 'lots.location.')));
        if ($route === null) {
            self::assertSame([], $routes);
        } else {
            self::assertCount(1, $routes);
            self::assertSame('lots.location.' . $route, $routes[0]->reference);
            self::assertSame(42, $routes[0]->sceneId);
        }
        self::assertSame($hp, $this->health->getHealth($this->character));
        self::assertSame($xp, $this->stats->getExperience($this->character));
        self::assertSame($turns, $this->health->getTurns($this->character));
        self::assertSame($money, $this->wealth->getGold($this->character));
        self::assertSame(4, $this->character->getProperty('charm'));
    }

    public static function adviceScenarios(): iterable
    {
        yield 'heal first even when XP is ready' => [4, 100, 8, 100, 'healer', 'Crisis Management'];
        yield 'training ready' => [10, 100, 8, 100, 'training', 'Campaign Training'];
        yield 'affordable defence' => [10, 0, 8, 100, 'armors', 'see Shannon'];
        yield 'keep fighting' => [10, 10, 8, 0, 'forest', 'Wilderness'];
        yield 'no turns' => [10, 10, 0, 0, null, 'out of Wilderness turns'];
        yield 'political exile' => [0, 100, 8, 100, null, 'political exile'];
        yield 'final challenge' => [150, 50000, 1, 0, 'dragon', 'final challenge', 15];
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

    public function testElixirsChargeTwoCapitalAndAreLimitedToOnePerCampaignWithNoLifetimeCap(): void
    {
        self::assertContains('Chester’s special drinks', $this->labels($this->visit('chester')));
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

        // An existing character at the old lifetime cap is eligible again next campaign.
        $this->character->setProperty('lots.chesterElixirCount', 3);
        $this->character->setProperty(DragonCounterHandler::CounterPropertyName, 3);
        self::assertContains('Talking Point (+1 attack, 2 Capital)', $this->labels($this->visit('elixirs')));
        $turns = $this->health->getTurns($this->character);
        $this->visit('elixir-health');
        self::assertSame(12, $this->health->getMaxHealth($this->character));
        self::assertSame(2, $this->wealth->getGems($this->character));
        self::assertSame($turns, $this->health->getTurns($this->character));

        self::assertStringContainsString('already had one', $this->pastime('elixir-attack'));
        self::assertSame(2, $this->stats->getAttack($this->character));
        self::assertSame(2, $this->wealth->getGems($this->character));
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

        $this->character->setProperty(NewDay::LastNewDayProperty, 108000);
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
        self::assertContains('Ask for an old campaign story', $this->labels($this->visit('chester')));
        $storyStage = $this->visit('campaign-story');
        $story = $storyStage->paragraphs['lots.inn.pastime']->text;
        self::assertStringContainsString('Three exclusives a year', $story);
        self::assertStringContainsString('1 extra Wilderness turn', $story);
        self::assertSame(10, $this->health->getTurns($this->character));
        self::assertSame(5, $this->wealth->getGold($this->character));
        self::assertNotContains('Ask for an old campaign story', $this->labels($storyStage));
        self::assertNotContains('Ask for an old campaign story', $this->labels($this->visit('chester')));
        self::assertStringContainsString('One story a day', $this->pastime('campaign-story'));
        self::assertSame(10, $this->health->getTurns($this->character));

        $this->character->setProperty(NewDay::LastNewDayProperty, 21660);
        self::assertNotContains('Ask for an old campaign story', $this->labels($this->visit('chester')));
        self::assertStringContainsString('One story a day', $this->pastime('campaign-story'));
        self::assertSame(10, $this->health->getTurns($this->character));

        $this->character->setProperty(NewDay::LastNewDayProperty, 108000);
        $this->storyRoll = 3;
        $this->storyIndex = 4;
        self::assertContains('Ask for an old campaign story', $this->labels($this->visit('chester')));
        $next = $this->pastime('campaign-story');
        self::assertStringContainsString('goddaughter Annalise', $next);
        self::assertStringContainsString('credibility is fully restored', $next);
        self::assertSame(10, $this->health->getTurns($this->character));

        $this->storyRoll = 1;
        $this->character->setProperty(NewDay::LastNewDayProperty, 194400);
        $max = $this->health->getMaxTurns($this->character);
        $this->health->setTurns($this->character, $max);
        self::assertStringContainsString('1 extra Wilderness turn', $this->pastime('campaign-story'));
        self::assertSame($max + 1, $this->health->getTurns($this->character));
        $this->pastime('campaign-story');
        self::assertSame($max + 1, $this->health->getTurns($this->character));
    }

    public function testDeadCharacterCannotClaimStoryReward(): void
    {
        $this->health->setHealth($this->character, 0);
        $this->health->setTurns($this->character, 4);
        self::assertNotContains('Ask for an old campaign story', $this->labels($this->visit('chester')));
        self::assertStringContainsString('out of exile', $this->pastime('campaign-story'));
        self::assertSame(4, $this->health->getTurns($this->character));

        $this->health->heal($this->character);
        $this->storyRoll = 1;
        self::assertContains('Ask for an old campaign story', $this->labels($this->visit('chester')));
        self::assertStringContainsString('1 extra Wilderness turn', $this->pastime('campaign-story'));
        self::assertSame(5, $this->health->getTurns($this->character));
    }

    #[DataProvider('storyRewards')]
    public function testEveryStoryGrantsItsOwnRewardOnlyOnce(int $index, int $extraTurns, int $health, int $maxHealth, ?string $buff, string $copy): void
    {
        $this->storyRoll = $index === 0 ? 1 : 3;
        $this->storyIndex = $index;
        $this->health->setTurns($this->character, 0);
        $this->health->setHealth($this->character, 4);
        $this->wealth->setGold($this->character, 20);
        $this->wealth->setGems($this->character, 2);
        self::assertStringContainsString($copy, $this->pastime('campaign-story'));
        self::assertStringContainsString('One story a day', $this->pastime('campaign-story'));
        self::assertSame($extraTurns, $this->health->getTurns($this->character));
        self::assertSame($health, $this->health->getHealth($this->character));
        self::assertSame($maxHealth, $this->health->getMaxHealth($this->character));
        self::assertSame(20, $this->wealth->getGold($this->character));
        self::assertSame(2, $this->wealth->getGems($this->character));
        $buffs = $this->buffs->getBuffs($this->character);
        if ($buff === null) {
            self::assertSame([], $buffs);
        } else {
            self::assertCount(1, $buffs);
            self::assertSame($buff === 'attack' ? 1.1 : 1.0, $buffs[0]->goodGuyAttackModifier);
            self::assertSame($buff === 'defence' ? 1.1 : 1.0, $buffs[0]->goodGuyDefenseModifier);
            self::assertSame(12, $buffs[0]->rounds);
            self::assertTrue($buffs[0]->expiresOnNewDay);
        }
    }

    public static function storyRewards(): iterable
    {
        yield 'Zune' => [0, 1, 4, 10, null, '1 extra Wilderness turn'];
        yield 'pollster' => [1, 0, 4, 10, 'attack', '+10% attack'];
        yield 'three questions' => [2, 3, 4, 10, null, '3 extra Wilderness turns'];
        yield 'Flair' => [3, 1, 4, 10, null, '1 extra Wilderness turn'];
        yield 'Annalise' => [4, 0, 10, 10, null, 'credibility is fully restored'];
        yield 'six chairs' => [5, 0, 4, 10, 'defence', '+10% defence'];
        yield 'canvassing' => [6, 2, 4, 10, null, '2 extra Wilderness turns'];
        yield 'signs' => [7, 0, 4, 11, null, '1 permanent maximum credibility'];
        yield 'applause' => [8, 2, 4, 10, null, '2 extra Wilderness turns'];
        yield 'wrong number' => [9, 0, 10, 10, null, 'credibility is fully restored'];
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
        $stage->addAction(ActionGroup::EMPTY, new Action(title: 'Return to the Public Square'));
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

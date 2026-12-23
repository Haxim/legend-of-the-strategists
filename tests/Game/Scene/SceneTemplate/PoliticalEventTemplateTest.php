<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\PoliticalEventTemplate;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\SceneRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(PoliticalEventTemplate::class)]
final class PoliticalEventTemplateTest extends TestCase
{
    public static function eventChoices(): iterable
    {
        $file = dirname(__DIR__, 4) . '/lots-content-pack/events.json';
        $events = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        foreach ($events as $event) {
            foreach ($event['choices'] as $choice) {
                foreach ([1, 3, 10, 15] as $level) {
                    yield $event['id'] . '/' . $choice['id'] . '/level-' . $level => [$event, $choice, 5 * $level, null, 2000, $level];
                }
            }
        }
        $reply = array_find($events, static fn (array $row): bool => $row['id'] === 'reply-all');
        yield 'Reply All at level one' => [$reply, $reply['choices'][0], 10, 'Result: −2 credibility, +14 XP.'];
        yield 'Reply All at two credibility' => [$reply, $reply['choices'][0], 2, 'Result: −1 credibility, +14 XP. You barely kept your credibility intact.'];
        yield 'Reply All at one credibility' => [$reply, $reply['choices'][0], 1, 'Result: +14 XP. You barely kept your credibility intact.'];
        yield 'Reply All at level ten' => [$reply, $reply['choices'][0], 100, 'Result: −15 credibility, +114 XP.', 2000, 10];
        yield 'High-level event cannot kill' => [$reply, $reply['choices'][1], 2, 'Result: −1 credibility. You barely kept your credibility intact.', 2000, 15];
        $panel = array_find($events, static fn (array $row): bool => $row['id'] === 'zain-chair');
        yield 'Healing clamps to room available' => [$panel, $panel['choices'][1], 9, 'Result: +1 credibility.'];
        yield 'No healing at full credibility' => [$panel, $panel['choices'][1], 10, 'Result: No stat changes. Your credibility was already full.'];
        yield 'Unavailable stored money cost' => [$events[0], $events[0]['choices'][0], 10, null, 10];
    }

    #[DataProvider('eventChoices')]
    public function testEventScalesStoredEffectsAndReportsOnlyActualChanges(
        array $event, array $choice, int $startingHealth, ?string $exactResult = null, int $startingMoney = 500, int $level = 1,
    ): void {
        $dice = new DiceBag();
        $actions = new ActionService();
        $gameState = $this->createStub(GameStateService::class);
        $health = new HealthHandler($gameState, null);
        $stats = new StatsHandler(null, $this->createStub(EquipmentHandler::class));
        $handlers = new HandlerRegistry();
        $handlers->addHandler(DragonCounterHandler::class, new DragonCounterHandler(null, $dice, null, $health, $stats, $actions));
        $handlers->addHandler(HealthHandler::class, $health);
        $handlers->addHandler(StatsHandler::class, $stats);
        $wealth = new WealthHandler($gameState, null);
        $handlers->addHandler(WealthHandler::class, $wealth);
        $content = new CampaignContent($handlers, $dice);

        $stored = $event;
        foreach ($stored['choices'] as &$storedChoice) {
            $storedChoice['result'] = 'Old result saved at import';
        }
        unset($storedChoice);
        $scene = new Scene(title: $event['title'], description: 'Old scene saved at import', templateConfig: $stored);
        $forest = new Scene(title: 'The Political Wilderness');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($forest, 42);
        $repository = $this->createStub(SceneRepository::class);
        $repository->method('find')->willReturn($forest);
        $specials = new SpecialService($repository, $dice, $this->createStub(SceneRenderer::class), $this->createStub(LoggerInterface::class));
        $template = new PoliticalEventTemplate($content, $handlers, $specials, $actions);

        $character = new Character(name: 'Testim', level: $level);
        $health->setTurns($character, 30);
        $stage = new Stage(owner: $character, scene: $scene);
        $stage->setProperty(SpecialService::StageReferrerProperty, 42);
        $actions->resetActionGroups($stage);

        $wealth->setGold($character, $startingMoney);
        $health->setHealth($character, $startingHealth);
        $template->setSceneChangeParameter($stage, new Action($scene), $scene);
        $template->onSceneChange();
        self::assertSame($event['description'], $stage->paragraphs[Stage::SceneText]->text);
        $actions->resetActionGroups($stage);

        $template->setSceneChangeParameter($stage, new Action($scene, parameters: ['choice' => $choice['id']]), $scene);
        $template->onSceneChange();

        $delta = $choice['effects'];
        $maxHealth = 10 * $level;
        $xp = $delta['xp'] ?? 0;
        $money = $delta['money'] ?? 0;
        $hp = $delta['hp'] ?? 0;
        if ($xp !== 0) $delta['xp'] = (int) round($content->typicalWildernessXp($character) * min(2, .5 + abs($xp) / 30));
        if ($money !== 0) $delta['money'] = (int) round($content->typicalWildernessMoney($character) * 1.5 * $money / ($money > 0 ? 50 : 100));
        if ($hp !== 0) $delta['hp'] = ($hp < 0 ? -1 : 1) * max(1, (int) round($maxHealth * abs($hp) / 20));
        $expectedMoney = $startingMoney + ($delta['money'] ?? 0);
        if ($expectedMoney < 0) {
            self::assertSame($startingMoney, $wealth->getGold($character));
            self::assertArrayNotHasKey($event['id'] . '.changes', $stage->paragraphs);
            self::assertStringContainsString(abs($expectedMoney) . ' more money', $stage->paragraphs[$event['id'] . '.unavailable.' . $choice['id']]->text);
            return;
        }
        $expectedHealth = max(1, min($maxHealth, $startingHealth + ($delta['hp'] ?? 0)));
        self::assertSame(30 + ($delta['turns'] ?? 0), $health->getTurns($character));
        self::assertSame($delta['xp'] ?? 0, $stats->getExperience($character));
        self::assertSame($expectedMoney, $wealth->getGold($character));
        self::assertSame($expectedHealth, $health->getHealth($character));
        self::assertSame($choice['result'], $stage->paragraphs[$event['id'] . '.result']->text);
        $result = $stage->paragraphs[$event['id'] . '.changes']->text;
        self::assertStringStartsWith('Result: ', $result);
        if ($exactResult !== null) {
            self::assertSame($exactResult, $result);
        }
        foreach (['credibility' => $expectedHealth - $startingHealth, 'money' => $delta['money'] ?? 0,
            'XP' => $delta['xp'] ?? 0, 'turn' => $delta['turns'] ?? 0] as $label => $difference) {
            if ($difference === 0) {
                continue;
            }
            self::assertStringContainsString(($difference > 0 ? '+' : '−') . abs($difference) . ' ' . $label, $result);
        }

        $remainingActions = array_values($stage->actionGroups[ActionGroup::EMPTY]->getActions());
        self::assertCount(1, $remainingActions);
        self::assertSame('Continue', $remainingActions[0]->title);
        self::assertSame(42, $remainingActions[0]->sceneId);
    }
}

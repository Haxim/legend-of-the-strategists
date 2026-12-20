<?php
declare(strict_types=1);
namespace LotGD2\Tests\Game\Social;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Repository\SceneRepository;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Game\Social\MorningBriefing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MorningBriefingTest extends TestCase
{
    #[TestWith(['2027-01-15T05:59:00Z', 'Jan 14 23:59 ABT'])]
    #[TestWith(['2027-01-15T06:00:00Z', 'Jan 15 00:00 ABT'])]
    #[TestWith(['2027-07-15T06:00:00Z', 'Jul 15 00:00 ABT'])]
    public function testBriefingTimestampsUseYearRoundAlbertaTime(string $utc, string $expected): void
    {
        self::assertSame($expected, MorningBriefing::formatTimestamp((new DateTimeImmutable($utc))->getTimestamp()));
    }

    public function testShowsNewestThirtyAcrossTwoPages(): void
    {
        $entries = array_map(static fn (int $id): array => [
            'id' => $id, 'kind' => 'victory', 'story' => "Game result {$id}", 'posted_at' => 0,
        ], range(80, 51));
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(3))->method('fetchAllAssociative')
            ->with('SELECT id, kind, story, posted_at FROM lots_briefing ORDER BY id DESC LIMIT 30')
            ->willReturnOnConsecutiveCalls($entries, $entries, array_slice($entries, 0, 2));
        $brief = new MorningBriefing($db);
        $actions = new ActionService();
        $template = new PoliticalWorldTemplate(
            new CampaignContent(new HandlerRegistry(), new DiceBag()),
            $this->createStub(CharacterRepository::class), $this->createStub(SceneRepository::class),
            $this->createStub(HealthHandler::class), $actions, $brief,
        );
        $scene = new Scene(title: 'The Morning Briefing');
        $scene->setProperty('lots.location', 'news');
        $stage = new Stage(owner: new Character(), scene: $scene);

        $render = static function (Action $action) use ($template, $stage, $scene, $actions): array {
            $stage->paragraphs = [];
            $actions->resetActionGroups($stage);
            $template->setSceneChangeParameter($stage, $action, $scene);
            $template->onSceneChange();
            return array_column($stage->actionGroups[ActionGroup::EMPTY]->getActions(), null, 'title');
        };
        $resultKeys = static fn (): array => array_values(array_filter(array_keys($stage->paragraphs),
            static fn (string $key): bool => $key !== 'lots.news.page'));
        $expected = static fn (int $start, int $end): array => array_map(static fn (int $id): string => "lots.news.{$id}", range($start, $end));

        $menu = $render(new Action($scene));
        self::assertSame($expected(80, 66), $resultKeys());
        self::assertSame('Dec 31 18:00 ABT · Game result 80', $stage->paragraphs['lots.news.80']->text);
        self::assertSame('Showing 1–15 of 30 recent events.', $stage->paragraphs['lots.news.page']->text);
        self::assertSame(['Older events', 'Refresh briefing'], array_keys($menu));

        $menu = $render($menu['Older events']);
        self::assertSame($expected(65, 51), $resultKeys());
        self::assertSame('Showing 16–30 of 30 recent events.', $stage->paragraphs['lots.news.page']->text);
        self::assertTrue($stage->paragraphs['lots.news.51']->kwargs['plainText']);
        self::assertSame(['Newer events', 'Refresh briefing'], array_keys($menu));
        self::assertSame(2, $menu['Refresh briefing']->getParameter('briefingPage'));
        self::assertSame(1, $menu['Newer events']->getParameter('briefingPage'));

        $menu = $render($menu['Refresh briefing']);
        self::assertSame($expected(80, 79), $resultKeys());
        self::assertSame(['Refresh briefing'], array_keys($menu));
    }

    public function testCollectsChronicleWithoutPublishingPrivateFightRewards(): void
    {
        $db = $this->createMock(Connection::class);
        $created = [];
        $db->expects(self::exactly(5))->method('insert')
            ->willReturnCallback(static function (string $table, array $row) use (&$created): int {
                $created[] = [$table, $row];
                return 1;
            });
        $brief = new MorningBriefing($db);
        $player = CharacterMailTest::character();
        $brief->victory($player, 4);
        $brief->comeback($player);
        $brief->duel($player, 'Robin', true, true);
        $brief->duel($player, 'Robin', false, false);
        $brief->duel(new \LotGD2\Entity\Mapped\Character(name: 'Fixture'), 'Robin', true, false);
        // One more write verifies append-only history, not overwriting each character’s previous item.
        $brief->victory($player, 5);
        self::assertSame(['victory', 'comeback', 'pvp', 'pvp', 'victory'],
            array_map(static fn (array $row): ?string => $row[1]['kind'] ?? null, $created));
        self::assertArrayNotHasKey('body', $created[2][1]);
    }
}

<?php
declare(strict_types=1);
namespace LotGD2\Tests\Game\Social;

use Doctrine\DBAL\Connection;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Game\Social\MorningBriefing;
use PHPUnit\Framework\TestCase;

final class MorningBriefingTest extends TestCase
{
    public function testCollectsChronicleAndSendsFightNoticeOnlyToTheDefender(): void
    {
        $db = $this->createMock(Connection::class);
        $created = [];
        $db->expects(self::exactly(5))->method('insert')
            ->willReturnCallback(static function (string $table, array $row) use (&$created): int {
                $created[] = [$table, $row];
                return 1;
            });
        $brief = new MorningBriefing($db, new CharacterMail($db));
        $player = CharacterMailTest::character();
        $brief->victory($player, 4);
        $brief->comeback($player);
        $brief->duel($player, 8, 'Robin', true, true);
        $brief->duel(new \LotGD2\Entity\Mapped\Character(name: 'Fixture'), 8, 'Robin', true, false);
        // One more write verifies append-only history, not overwriting each character’s previous item.
        $brief->victory($player, 5);
        self::assertSame(['victory', 'comeback', 'pvp', null, 'victory'],
            array_map(static fn (array $row): ?string => $row[1]['kind'] ?? null, $created));
        self::assertSame('lots_mail', $created[3][0]);
        self::assertSame(8, $created[3][1]['recipient_id']);
        self::assertSame(1, $created[3][1]['system_message']);
        self::assertStringContainsString('slept', $created[3][1]['body']);
        self::assertArrayNotHasKey('body', $created[2][1]);
    }
}

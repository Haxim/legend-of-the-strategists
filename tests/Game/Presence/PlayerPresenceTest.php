<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Presence;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Presence\PlayerPresence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversClass(PlayerPresence::class)]
final class PlayerPresenceTest extends TestCase
{
    public function testTouchOnlyRecordsPersistedCharacterAndNotUserIdentity(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('executeStatement')
            ->with(self::stringContains('ON DUPLICATE KEY UPDATE'), self::callback(
                static fn ($args): bool => count($args) === 2 && $args[0] === 18 && abs(time() - $args[1]) < 5,
            ));
        $presence = new PlayerPresence($db);
        $character = new Character(name: 'Alex');
        $presence->touch($character);
        (new ReflectionProperty(Character::class, 'id'))->setValue($character, 18);
        $presence->touch($character);
    }

    public function testListUsesSeparateActivityAndSleepWindowsAndReturnsOnlySafeColumns(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')
            ->with(self::stringContains('LIMIT 30'), self::callback(
                static fn ($args): bool => $args[0] - $args[1] === 86400 - 900,
            ))
            ->willReturn([
                ['name' => 'Alex', 'level' => '3', 'status' => 'active', 'account_id' => 22],
                ['name' => 'Robin', 'level' => '6', 'status' => 'asleep', 'shelter' => 'room'],
            ]);
        self::assertSame([
            ['name' => 'Alex', 'level' => 3, 'status' => 'active'],
            ['name' => 'Robin', 'level' => 6, 'status' => 'asleep'],
        ], (new PlayerPresence($db))->list());
    }
}

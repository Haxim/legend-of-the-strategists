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
            ->with(self::stringContains('previous_active = IF(last_active < ?'), self::callback(
                static fn ($args): bool => $args === [18, 108005, 108000],
            ));
        $presence = new PlayerPresence($db);
        $character = new Character(name: 'Alex');
        $presence->touch($character, 108005, 108000);
        (new ReflectionProperty(Character::class, 'id'))->setValue($character, 18);
        $presence->touch($character, 108005, 108000);
    }

    public function testPreviousDayPresenceSurvivesTodaysArrival(): void
    {
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE character_presence (character_id INTEGER PRIMARY KEY, last_active INTEGER NOT NULL, previous_active INTEGER)');
        $db->insert('character_presence', ['character_id' => 18, 'last_active' => 194405, 'previous_active' => 194399]);
        $character = new Character();
        (new ReflectionProperty(Character::class, 'id'))->setValue($character, 18);
        $presence = new PlayerPresence($db);
        self::assertTrue($presence->wasActiveBetween($character, 108000, 194400));
        $db->update('character_presence', ['previous_active' => 107999], ['character_id' => 18]);
        self::assertFalse($presence->wasActiveBetween($character, 108000, 194400));
        self::assertTrue($presence->wasActiveBetween($character, 194400, 280800));
        self::assertFalse($presence->wasActiveBetween(new Character(), 108000, 194400));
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

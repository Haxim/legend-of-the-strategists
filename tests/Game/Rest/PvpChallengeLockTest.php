<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Rest;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Rest\PvpChallengeLock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PvpChallengeLock::class)]
final class PvpChallengeLockTest extends TestCase
{
    public function testChallengeIsExclusiveAndCannotBeExtendedPastFiveMinutes(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is not installed.');
        }
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE campaign_sleep (character_id INT PRIMARY KEY, challenger_id INT NULL, challenge_until INT NULL, raided INT NOT NULL)');
        $db->insert('campaign_sleep', ['character_id' => 4, 'raided' => 0]);
        $lock = new PvpChallengeLock($db);

        self::assertTrue($lock->reserve(4, 9, 1000));
        self::assertFalse($lock->reserve(4, 8, 1299));
        self::assertFalse($lock->reserve(4, 9, 1299));
        self::assertSame(1300, (int) $db->fetchOne('SELECT challenge_until FROM campaign_sleep WHERE character_id=4'));
        self::assertTrue($lock->reserve(4, 8, 1300));

        // A stale timeout from the original challenge cannot release a new one.
        $lock->release(4, 9, 1300);
        self::assertSame(8, (int) $db->fetchOne('SELECT challenger_id FROM campaign_sleep WHERE character_id=4'));
        $lock->release(4, 8, 1600);
        self::assertNull($db->fetchOne('SELECT challenger_id FROM campaign_sleep WHERE character_id=4'));
        $db->update('campaign_sleep', ['raided' => 1], ['character_id' => 4]);
        self::assertFalse($lock->reserve(4, 7, 1601));

        // Waking removes the sleeper before another challenge can claim them.
        $db->delete('campaign_sleep', ['character_id' => 4]);
        self::assertFalse($lock->reserve(4, 7, 1602));
    }

    public function testWaitingScreenIsSeparateFromTheSavedSceneAndIncludesProgress(): void
    {
        $db = $this->createMock(Connection::class);
        $reads = [
            ['challenger_id' => 8, 'challenge_until' => 1300],
            ['name' => 'A rival', 'properties' => '{"lots.restDuel":{"id":4,"hp":15}}'],
        ];
        $db->expects(self::exactly(2))->method('fetchAssociative')->willReturnCallback(
            static function (string $sql, array $params) use (&$reads): array {
                if (count($reads) === 2) {
                    self::assertStringContainsString('challenge_until > ? FOR UPDATE', $sql);
                    self::assertSame([4, 1240], $params);
                } else {
                    self::assertSame([8], $params);
                }
                return array_shift($reads);
            },
        );
        $character = new Character();
        (new \ReflectionProperty(Character::class, 'id'))->setValue($character, 4);
        $character->stage = new Stage(owner: $character, title: 'Saved scene');
        $wait = (new PvpChallengeLock($db))->waitingStage($character, 1240);
        self::assertSame('Saved scene', $character->stage->title);
        self::assertTrue($wait->getProperty(PvpChallengeLock::WAITING));
        self::assertSame([], $wait->actionGroups);
        self::assertStringContainsString('15', $wait->paragraphs['lots.rest.waiting']->text);
        self::assertStringContainsString('at most 1 more minute', $wait->paragraphs['lots.rest.waiting']->text);
    }
}

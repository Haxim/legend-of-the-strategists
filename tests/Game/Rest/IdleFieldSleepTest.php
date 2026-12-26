<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Rest;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Battle\Fighter;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Rest\IdleFieldSleep;
use LotGD2\Game\Stage\ActionService;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IdleFieldSleep::class)]
final class IdleFieldSleepTest extends TestCase
{
    public function testFieldListingUsesAnExactFifteenMinuteThresholdWithoutAddingSleepRows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('insert');
        $db->expects(self::once())->method('fetchAllAssociative')->with(
            self::callback(static fn(string $sql) => str_contains($sql, "s.shelter IN ('fields', 'idle')") && !str_contains($sql, 'LIMIT')),
            [7, 4, 100000 - 86400, 100000, 100000 - 86400 - 900, 100000 - 900, 7, 4],
        )->willReturn([['character_id' => 9, 'level' => 5, 'name' => 'Rival']]);
        self::assertSame(9, $this->service($db)->targets($this->character(), 100000)[0]['character_id']);
    }

    public function testCurrentReadRejectsReturningPlayersWithoutStoringASleeper(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls(false, 9);
        $db->expects(self::once())->method('fetchAssociative')->with(
            self::stringContains('FOR UPDATE'), [9, 12700, 99100, 7, 4],
        )->willReturn(false);
        $db->expects(self::never())->method('insert');
        self::assertFalse($this->service($db)->materialize($this->character(), 9, 100000));
    }

    public function testAnEligibleHuntPersistsAnIdleSleeperAtTheThreshold(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturnOnConsecutiveCalls(false, 9);
        $db->method('fetchAssociative')->willReturn(['account_id' => 8, 'level' => 5, 'last_active' => 99100]);
        $db->expects(self::once())->method('insert')->with('campaign_sleep', [
            'character_id' => 9, 'account_id' => 8, 'level' => 5, 'shelter' => 'idle',
            'started_at' => 100000, 'raid_loss' => 0, 'raided' => 0,
        ])->willReturn(1);
        self::assertTrue($this->service($db)->materialize($this->character(), 9, 100000));
    }

    public function testWakingFromIdlePreservesAFightAndAppliesTheLossOnce(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturnOnConsecutiveCalls(99000, 100000);
        $db->method('fetchAssociative')->willReturnOnConsecutiveCalls(['raided' => 1, 'raid_loss' => 6], false);
        $db->expects(self::exactly(2))->method('executeStatement')->with(
            self::stringContains('character_presence'), [4, 100000, 21600],
        )->willReturn(1);
        $db->expects(self::once())->method('delete')->with('campaign_sleep', ['character_id' => 4, 'shelter' => 'idle']);
        $sleeper = $this->character();
        $sleeper->stage = new Stage(owner: $sleeper, title: 'Unfinished fight');
        $battle = new BattleState(new Fighter('Player', 4, null, 9, 3, 3), new Fighter('Opponent', 4, null, 10, 3, 3));
        $sleeper->stage->addAttachment(new Attachment(), data: ['battleState' => $battle]);
        $idle = $this->service($db);

        self::assertStringContainsString('lost 6 credibility', $idle->arrive($sleeper, 100000));
        self::assertSame('Unfinished fight', $sleeper->stage->title);
        self::assertSame(3, $sleeper->stage->attachments[0]['data']['battleState']->goodGuy->health);
        self::assertSame(3, $sleeper->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(50000, $sleeper->getProperty(CampaignRest::DAY_RAIDED));
        self::assertNull($idle->arrive($sleeper, 100000));
    }

    public function testDefeatProtectsTheDefenderWithoutTouchingCredibilityOrTurns(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturn(99000);
        $db->method('fetchAssociative')->willReturn(['raided' => 1, 'raid_loss' => 0]);
        $db->expects(self::once())->method('delete')->with('campaign_sleep', ['character_id' => 4, 'shelter' => 'idle']);
        $sleeper = $this->character();
        $sleeper->stage = new Stage(owner: $sleeper);
        $sleeper->setProperty(HealthHandler::Turns, 6);
        self::assertStringContainsString('character mail', $this->service($db)->arrive($sleeper, 100000));
        self::assertSame(9, $sleeper->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(6, $sleeper->getProperty(HealthHandler::Turns));
        self::assertSame(50000, $sleeper->getProperty(CampaignRest::DAY_RAIDED));
    }

    private function character(): Character
    {
        $account = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($account, 7);
        $character = new Character(level: 4, properties: [
            NewDay::LastNewDayProperty => 50000,
            HealthHandler::HealthPropertyName => 9,
        ]);
        (new \ReflectionProperty(Character::class, 'id'))->setValue($character, 4);
        $character->account = $account;
        return $character;
    }

    private function service(Connection $db): IdleFieldSleep
    {
        return new IdleFieldSleep($db, new PlayerPresence($db), new HealthHandler($this->createStub(GameStateService::class), null),
            new NewDay(new NullLogger(), new ActionService(), new EventDispatcher()));
    }
}

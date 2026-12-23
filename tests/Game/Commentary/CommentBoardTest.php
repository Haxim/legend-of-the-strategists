<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Commentary;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Commentary\CommentBoard;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversClass(CommentBoard::class)]
final class CommentBoardTest extends TestCase
{
    public function testBoardIsScopedByLocationAndReturnsPlainAndStyledText(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetchAllAssociative')->with($this->stringContains('LIMIT 8'), ['flowers'])
            ->willReturn([['body' => '`2Hello', 'created_at' => '2026-12-19 17:00:00', 'name' => 'Alex']]);
        $board = new CommentBoard($db, new HealthHandler($this->createStub(GameStateService::class), null));
        $scene = new Scene();
        $scene->setProperty('lots.location', 'flowers');
        $this->assertSame('flowers', $board->location(new Stage(scene: $scene)));
        $this->assertNull($board->location(new Stage()));
        $row = $board->recent('flowers', 8)[0];
        $this->assertSame('Hello', $row['plain']);
        $this->assertSame([['text' => 'Hello', 'colour' => 'green']], $row['segments']);
    }

    public function testOnlyGatheringPlacesHaveBoardsAndTheirKeysAreDistinct(): void
    {
        $board = new CommentBoard($this->createStub(Connection::class), new HealthHandler($this->createStub(GameStateService::class), null));
        $scene = new Scene();
        $stage = new Stage(scene: $scene);
        foreach (['village', 'forest', 'graveyard', 'bank'] as $place) {
            $scene->setProperty('lots.location', $place);
            self::assertNull($board->location($stage));
        }
        foreach (['inn', 'flowers', 'stalkinghorse'] as $place) {
            $scene->setProperty('lots.location', $place);
            self::assertSame($place, $board->location($stage));
        }
        $stage->setProperty('lots.sleeping', 'room');
        self::assertNull($board->location($stage));
    }

    public function testInnBoardIsUnavailableUntilThePlayerReturnsToTheBar(): void
    {
        $board = new CommentBoard($this->createStub(Connection::class), new HealthHandler($this->createStub(GameStateService::class), null));
        $scene = new Scene();
        $scene->setProperty('lots.location', 'inn');
        $stage = new Stage(scene: $scene);
        $stage->setProperty(PoliticalInnTemplate::TALK_SHOP, true);
        self::assertNull($board->location($stage));
        $stage->setProperty(PoliticalInnTemplate::TALK_SHOP, false);
        $stage->setProperty(PoliticalInnTemplate::CHESTER_MENU, true);
        self::assertNull($board->location($stage));
        $stage->setProperty(PoliticalInnTemplate::CHESTER_MENU, false);
        self::assertSame('inn', $board->location($stage));
    }

    public function testPostStoresTheOriginalColourCodesForBothClients(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn ($run) => $run());
        $db->method('fetchOne')->willReturnOnConsecutiveCalls(7, null);
        $db->expects($this->once())->method('insert')->with('scene_comment', $this->callback(static fn (array $values) =>
            $values['author_id'] === 7 && $values['location'] === 'flowers' && $values['body'] === '`2Hello',
        ))->willReturn(1);
        $this->assertNull((new CommentBoard($db, new HealthHandler($this->createStub(GameStateService::class), null)))->post($this->character(), 'flowers', ' `2Hello '));
    }

    public function testPurgatoryBoardIsAvailableOnlyToExiledCharactersBetweenFights(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')
            ->with(self::stringContains('WHERE p.location'), [CommentBoard::PURGATORY])
            ->willReturn([['body' => 'See you after the comeback.', 'created_at' => '2026-12-20 01:00:00', 'name' => 'Alex']]);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn ($run) => $run());
        $db->method('fetchOne')->willReturnOnConsecutiveCalls(7, null);
        $db->expects(self::once())->method('insert')->with('scene_comment', self::callback(static fn (array $values) =>
            $values['location'] === CommentBoard::PURGATORY && $values['body'] === 'See you after the comeback.',
        ))->willReturn(1);
        $health = new HealthHandler($this->createStub(GameStateService::class), null);
        $board = new CommentBoard($db, $health);
        $character = $this->character();
        $scene = new Scene(title: 'Political Purgatory');
        $scene->setProperty('lots.location', 'graveyard');
        $character->stage = new Stage(owner: $character, scene: $scene);

        self::assertNull($board->location($character->stage));
        self::assertSame([], $board->recent(CommentBoard::PURGATORY, viewer: $character));
        self::assertSame('That board is not available.', $board->post($character, CommentBoard::PURGATORY, 'Not in exile.'));

        $health->setHealth($character, 0);
        self::assertSame(CommentBoard::PURGATORY, $board->location($character->stage));
        self::assertNull($board->post($character, CommentBoard::PURGATORY, 'See you after the comeback.'));
        self::assertSame('See you after the comeback.', $board->recent(CommentBoard::PURGATORY, viewer: $character)[0]['plain']);
        self::assertSame([], $board->recent(CommentBoard::PURGATORY));

        $battle = $this->createStub(BattleState::class);
        $battle->method('isOver')->willReturn(false);
        $character->stage->addAttachment(new Attachment(), [], ['battleState' => $battle]);
        self::assertNull($board->location($character->stage));
        self::assertSame([], $board->recent(CommentBoard::PURGATORY, viewer: $character));
        $character->stage->clearAttachments();

        $scene->setProperty('lots.location', 'inn');
        self::assertSame('inn', $board->location($character->stage));
        self::assertSame([], $board->recent(CommentBoard::PURGATORY, viewer: $character));
        self::assertSame('That board is not available.', $board->post($character, CommentBoard::PURGATORY, 'Not in Purgatory.'));
    }

    public function testPostingDoesNotAcceptEmptyOrRapidRepeatMessages(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('transactional')->willReturnCallback(static fn ($run) => $run());
        $db->method('fetchOne')->willReturnOnConsecutiveCalls(7, gmdate('Y-m-d H:i:s'));
        $db->expects($this->never())->method('insert');
        $board = new CommentBoard($db, new HealthHandler($this->createStub(GameStateService::class), null));
        $character = $this->character();

        $this->assertSame('Write something before posting.', $board->post($character, 'flowers', '`2 `0'));
        $this->assertSame('Wait 15 seconds between posts.', $board->post($character, 'flowers', 'Hello again'));
    }

    private function character(): Character
    {
        $user = new User();
        (new ReflectionProperty(User::class, 'id'))->setValue($user, 9);
        $character = new Character(name: 'Alex');
        (new ReflectionProperty(Character::class, 'id'))->setValue($character, 7);
        $character->account = $user;
        return $character;
    }
}

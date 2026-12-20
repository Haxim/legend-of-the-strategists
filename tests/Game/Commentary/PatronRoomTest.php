<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Commentary;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Commentary\CommentBoard;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Security\PatronRoomAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(CommentBoard::class)]
#[CoversClass(PatronRoomAccess::class)]
final class PatronRoomTest extends TestCase
{
    #[TestWith([200, false])]
    #[TestWith([503, true])]
    public function testRolelessMembersAndUnavailableVerificationCannotReadOrPost(int $status, bool $allowed): void
    {
        $http = new MockHttpClient(new MockResponse(json_encode(['allowed' => $allowed]), ['http_code' => $status]));
        $access = new PatronRoomAccess($http, 'http://discord:9797', 'test-secret');
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchAllAssociative');
        $db->expects(self::never())->method('transactional');
        $board = new CommentBoard($db, new HealthHandler($this->createStub(GameStateService::class), null), $access);
        $viewer = $this->character();

        self::assertNull($board->location($viewer->stage));
        self::assertSame([], $board->recent(PatronRoomAccess::BOARD, viewer: $viewer));
        self::assertSame('That board is not available.', $board->post($viewer, PatronRoomAccess::BOARD, 'Not stored.'));
    }

    public function testLinkedMemberCanReadOnlyFromInsideThePrivateRoom(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            ++$calls;
            self::assertSame('GET', $method);
            self::assertSame('http://discord:9797/member/123456789123456789', $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertStringContainsString(hash_hmac('sha256', 'lots-discord-role:123456789123456789', 'test-secret'),
                implode(' ', $options['headers']));
            return new MockResponse('{"allowed":true}');
        });
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')->with(self::stringContains('WHERE p.location'), [PatronRoomAccess::BOARD])
            ->willReturn([['name' => 'Viewer', 'body' => 'Private discussion', 'created_at' => '2026-12-20 01:00:00']]);
        $board = new CommentBoard($db, new HealthHandler($this->createStub(GameStateService::class), null), new PatronRoomAccess($http, 'http://discord:9797', 'test-secret'));
        $viewer = $this->character();
        self::assertSame(PatronRoomAccess::BOARD, $board->location($viewer->stage));
        self::assertSame('Private discussion', $board->recent(PatronRoomAccess::BOARD, viewer: $viewer)[0]['plain']);
        self::assertSame([], $board->recent(PatronRoomAccess::BOARD));
        $viewer->stage->setProperty(PatronRoomAccess::INSIDE, false);
        self::assertSame('inn', $board->location($viewer->stage));
        self::assertSame([], $board->recent(PatronRoomAccess::BOARD, viewer: $viewer));
        self::assertSame(1, $calls);
    }

    public function testUnlinkedAccountCannotUseMemberLookup(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('An unlinked account must not contact Discord.');
        });
        $viewer = $this->character();
        $viewer->account = new User();
        self::assertFalse((new PatronRoomAccess($http, 'http://discord:9797', 'test-secret'))->allows($viewer));
    }

    private function character(): Character
    {
        $account = (new User())->setDiscordId('123456789123456789');
        (new \ReflectionProperty(User::class, 'id'))->setValue($account, 5);
        $viewer = new Character(name: 'Viewer');
        $viewer->account = $account;
        (new \ReflectionProperty(Character::class, 'id'))->setValue($viewer, 6);
        $scene = new Scene();
        $scene->setProperty('lots.location', 'inn');
        $viewer->stage = new Stage(owner: $viewer, scene: $scene);
        $viewer->stage->setProperty(PatronRoomAccess::INSIDE, true);
        return $viewer;
    }
}

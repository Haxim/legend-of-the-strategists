<?php
declare(strict_types=1);

namespace LotGD2\Tests\Twig;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Commentary\CommentBoard;
use LotGD2\Game\Error\InvalidActionError;
use LotGD2\Game\GameLoop;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Security\CharacterAccess;
use LotGD2\Twig\Component\Live\Game;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class GameActionRecoveryTest extends TestCase
{
    public function testAnOutOfDateWebActionRefreshesInsteadOfThrowing(): void
    {
        $account = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($account, 7);
        $character = new Character(name: 'Fixture');
        $character->account = $account;
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($account);
        $security->method('isGranted')->willReturn(true);
        $loop = $this->createMock(GameLoop::class);
        $loop->expects(self::once())->method('setCharacter')->with($character)->willReturnSelf();
        $loop->expects(self::once())->method('takeAction')->with($character, 'old-id')
            ->willThrowException(new InvalidActionError('Not in the current action menu.'));
        $loop->expects(self::never())->method('wentToSleep');

        $db = $this->createStub(Connection::class);
        $registry = new HandlerRegistry();
        $health = new HealthHandler($this->createStub(GameStateService::class), null);
        $game = new Game($loop, new CharacterAccess($security), $registry,
            new CampaignContent($registry, new DiceBag()), new CommentBoard($db, $health), new CharacterMail($db));
        $game->character = $character;
        self::assertNull($game->takeAction('old-id'));
        self::assertStringContainsString('scene has been refreshed', $game->actionNotice);
    }
}

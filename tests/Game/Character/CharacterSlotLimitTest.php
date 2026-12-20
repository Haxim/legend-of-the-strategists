<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Character;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Character\CharacterService;
use LotGD2\Game\Character\CharacterTitleService;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Security\CharacterAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[CoversClass(CharacterService::class)]
final class CharacterSlotLimitTest extends TestCase
{
    #[TestWith([4, true])]
    #[TestWith([5, false])]
    #[TestWith([8, false])]
    public function testFactoryEnforcesFiveWithoutDeletingExistingCharacters(int $existing, bool $allowed): void
    {
        $account = new User();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($account);
        $security->method('isGranted')->willReturn(true);
        $characters = $this->createMock(CharacterRepository::class);
        $characters->expects(self::exactly(2))->method('count')->with(['account' => $account])->willReturn($existing);
        $service = new CharacterService(
            new CharacterAccess($security), $this->createStub(EventDispatcherInterface::class),
            $characters, $this->createStub(CharacterTitleService::class),
        );
        self::assertSame(5, $service->getTotalSlots());
        self::assertSame($allowed ? 1 : 0, $service->getAvailableSlots());

        $em = $this->createMock(EntityManagerInterface::class);
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn ($fn) => $fn());
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::once())->method('lock')->with($account, LockMode::PESSIMISTIC_WRITE);
        $candidate = new Character(name: 'Another volunteer');
        $em->expects($allowed ? self::once() : self::never())->method('persist')->with($candidate);
        $em->expects($allowed ? self::once() : self::never())->method('flush');

        if (!$allowed) {
            $this->expectException(UnprocessableEntityHttpException::class);
        }
        $service->saveNewCharacter($candidate, $em);
        self::assertSame($account, $candidate->account);
    }
}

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
use LotGD2\Game\Character\ReservedCharacterNames;
use LotGD2\Game\Character\ReservedCharacterNameException;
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

    #[TestWith(['Corey'])]
    #[TestWith(['COREYHOGAN'])]
    #[TestWith(['corey_hogan'])]
    #[TestWith(['Ｃｏｒｅｙ．Ｈｏｇａｎ'])]
    #[TestWith(['Córéy-Hógan'])]
    #[TestWith(['corey_hogan2'])]
    #[TestWith(['Carter'])]
    #[TestWith(['Annalise Klingbeil'])]
    #[TestWith(['Producer Haxim'])]
    #[TestWith(['Chester’s'])]
    public function testReservedVariantsRequireTheirOwnLinkedDiscordAccount(string $name): void
    {
        $names = new ReservedCharacterNames();
        self::assertTrue($names->isUnavailable($name, null));
        self::assertTrue($names->isUnavailable($name, '123456789012345678'));
    }

    public function testVerifiedCastIdOnlyUnlocksThatPersonsAliases(): void
    {
        $names = new ReservedCharacterNames('{"corey":"123456789012345678"}');
        self::assertFalse($names->isUnavailable('Corey_Hogan', '123456789012345678'));
        self::assertTrue($names->isUnavailable('Corey_Hogan', '123456789012345679'));
        self::assertTrue($names->isUnavailable('Corey_Hogan', null));
        self::assertTrue($names->isUnavailable('Carter', '123456789012345678'));
        self::assertFalse($names->isUnavailable('Casey Carter', null));
        self::assertFalse($names->isUnavailable('Carterson', null));
        self::assertTrue((new ReservedCharacterNames('{bad json'))->isUnavailable('Corey', '123456789012345678'));
    }

    public function testReservedNameCannotBePersistedByTheCreationService(): void
    {
        $account = (new User())->setDiscordId('123456789012345679');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($account);
        $security->method('isGranted')->willReturn(true);
        $service = new CharacterService(
            new CharacterAccess($security), $this->createStub(EventDispatcherInterface::class),
            $this->createStub(CharacterRepository::class), $this->createStub(CharacterTitleService::class),
            new ReservedCharacterNames('{"corey":"123456789012345678"}'),
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $this->expectException(ReservedCharacterNameException::class);
        $service->saveNewCharacter(new Character(name: 'corey_hogan'), $em);
    }
}

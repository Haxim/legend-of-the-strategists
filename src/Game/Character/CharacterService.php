<?php
declare(strict_types=1);

namespace LotGD2\Game\Character;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Event\NewEntityEvent;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Security\CharacterAccess;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class CharacterService
{
    public const int CharacterSlotLimit = 5;
    const string CharacterFormExtensionEventName = "lotgd2_character_FormExtension";
    const string NewCharacterEventName = "lotgd2_character_new";

    public function __construct(
        private readonly CharacterAccess $access,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly CharacterRepository $characterRepository,
        private readonly CharacterTitleService $titleService,
        private readonly ReservedCharacterNames $reservedNames = new ReservedCharacterNames(),
    ) {

    }

    /**
     * @return Character[]
     */
    public function getAllCharacters(

    ): array {
        return $this->characterRepository->findBy(['account' => $this->access->account()], ['id' => 'ASC']);
    }

    public function getTotalSlots(): int
    {
        return self::CharacterSlotLimit;
    }

    public function getAvailableSlots(): int
    {
        return max(0, $this->getTotalSlots() - $this->getUsedSlots());
    }

    public function getUsedSlots(): int
    {
        return $this->characterRepository->count(['account' => $this->access->account()]);
    }

    public function saveNewCharacter(Character $character, EntityManagerInterface $em): void
    {
        $account = $this->access->account();
        if ($this->reservedNames->isUnavailable($character->name ?? '', $account->getDiscordId())) {
            throw new ReservedCharacterNameException(ReservedCharacterNames::MESSAGE);
        }
        $connection = $em->getConnection();
        $connection->transactional(function () use ($account, $character, $em): void {
            // Serialize slot checks for this account even if two creation requests arrive together.
            $em->lock($account, LockMode::PESSIMISTIC_WRITE);
            if ($this->getAvailableSlots() === 0) {
                throw new UnprocessableEntityHttpException('You have no character slots available.');
            }

            $character->account = $account;
            $this->newCharacter($character);
            $em->persist($character);
            $em->flush();
        });
    }

    public function newCharacter(Character $character): void
    {
        $this->titleService->setNextTitle($character);

        $event = new NewEntityEvent($character);
        $this->eventDispatcher->dispatch($event, self::NewCharacterEventName);
    }
}

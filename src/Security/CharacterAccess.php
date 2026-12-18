<?php
declare(strict_types=1);

namespace LotGD2\Security;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class CharacterAccess
{
    public function __construct(private Security $security)
    {
    }

    public function account(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->security->isGranted('ROLE_USER')) {
            throw new AccessDeniedException();
        }

        return $user;
    }

    public function requireOwnership(?Character $character): void
    {
        $accountId = $this->account()->getId();
        if ($accountId === null || $character?->account?->getId() !== $accountId) {
            throw new AccessDeniedException();
        }
    }

    public function requireStageOwnership(Character $character, ?Character $stageOwner): void
    {
        $this->requireOwnership($character);
        if ($stageOwner?->id !== $character->id) {
            throw new AccessDeniedException();
        }
    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Entity\Mapped;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'character_presence')]
#[ORM\Index(name: 'IDX_CHARACTER_PRESENCE_TIME', columns: ['last_active'])]
class CharacterPresence
{
    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $character,
        #[ORM\Column]
        private int $lastActive,
        #[ORM\Column(nullable: true)]
        private ?int $previousActive = null,
    ) {
    }
}

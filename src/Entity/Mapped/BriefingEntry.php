<?php
declare(strict_types=1);
namespace LotGD2\Entity\Mapped;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'lots_briefing')]
class BriefingEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 16)]
        private string $kind,
        #[ORM\Column(length: 240)]
        private string $story,
        #[ORM\Column]
        private int $postedAt,
    ) {
    }
}

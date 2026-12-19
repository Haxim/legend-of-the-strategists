<?php
declare(strict_types=1);

namespace LotGD2\Entity\Mapped;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'scene_comment')]
#[ORM\Index(name: 'IDX_LOTS_COMMENT_LOCATION', columns: ['location', 'id'])]
#[ORM\Index(name: 'IDX_LOTS_COMMENT_AUTHOR', columns: ['author_id', 'created_at'])]
class SceneComment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Character::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $author,
        #[ORM\Column(length: 20)]
        private string $location,
        #[ORM\Column(length: 400)]
        private string $body,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
    }
}

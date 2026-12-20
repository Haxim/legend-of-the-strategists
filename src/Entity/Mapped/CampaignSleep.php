<?php
declare(strict_types=1);

namespace LotGD2\Entity\Mapped;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'campaign_sleep')]
#[ORM\Index(name: 'IDX_CAMPAIGN_SLEEP_TARGET', columns: ['shelter', 'raided', 'level', 'started_at'])]
class CampaignSleep
{
    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $character,
        #[ORM\Column]
        private int $accountId,
        #[ORM\Column]
        private int $level,
        #[ORM\Column(length: 8)]
        private string $shelter,
        #[ORM\Column]
        private int $startedAt,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $raided,
        #[ORM\Column]
        private int $raidLoss,
        #[ORM\Column(nullable: true)]
        private ?int $challengerId = null,
        #[ORM\Column(nullable: true)]
        private ?int $challengeUntil = null,
    ) {
    }
}

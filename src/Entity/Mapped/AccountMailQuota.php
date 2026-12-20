<?php
declare(strict_types=1);

namespace LotGD2\Entity\Mapped;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(columns: ['expires_at'], name: 'IDX_ACCOUNT_MAIL_QUOTA_EXPIRY')]
final class AccountMailQuota
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $bucket;

    #[ORM\Column]
    private int $used;

    #[ORM\Column]
    private int $expiresAt;
}

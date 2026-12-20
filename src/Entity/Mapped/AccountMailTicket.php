<?php
declare(strict_types=1);

namespace LotGD2\Entity\Mapped;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(columns: ['expires_at'], name: 'IDX_ACCOUNT_MAIL_TICKET_EXPIRY')]
final class AccountMailTicket
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $digest;

    #[ORM\Column(length: 12)]
    private string $purpose;

    #[ORM\Column(length: 255)]
    private string $email;

    #[ORM\Column(nullable: true)]
    private ?int $userId;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $passwordVersion;

    #[ORM\Column]
    private int $expiresAt;
}

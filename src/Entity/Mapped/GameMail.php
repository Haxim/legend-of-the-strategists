<?php
declare(strict_types=1);
namespace LotGD2\Entity\Mapped;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'lots_mail')]
#[ORM\Index(name: 'IDX_LOTS_MAIL_INBOX', columns: ['recipient_id', 'id'])]
#[ORM\Index(name: 'IDX_LOTS_MAIL_UNREAD', columns: ['recipient_id', 'read_at'])]
#[ORM\Index(name: 'IDX_LOTS_MAIL_SENT', columns: ['sender_id', 'posted_at'])]
class GameMail
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $recipient,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Character $sender,
        #[ORM\Column(length: 50)]
        private string $senderName,
        #[ORM\Column(length: 70)]
        private string $subject,
        #[ORM\Column(length: 1200)]
        private string $body,
        #[ORM\Column]
        private int $postedAt,
        #[ORM\Column(nullable: true)]
        private ?int $readAt = null,
        #[ORM\Column(options: ["default" => false])]
        private bool $systemMessage = false,
    ) {
    }
}

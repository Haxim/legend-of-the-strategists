<?php
declare(strict_types=1);
namespace LotGD2\Game\Social;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;

final readonly class CharacterMail
{
    public function __construct(private Connection $db)
    {
    }

    public function inbox(Character $character, int $limit = 20, ?int $before = null): array
    {
        $limit = max(1, min(50, $limit));
        $args = [$character->id];
        $cursor = '';
        if ($before !== null) {
            $cursor = ' AND id < ?';
            $args[] = $before;
        }
        return $this->db->fetchAllAssociative(
            "SELECT id, sender_name, subject, posted_at, read_at, system_message FROM lots_mail
             WHERE recipient_id = ? {$cursor} ORDER BY id DESC LIMIT {$limit}", $args,
        );
    }

    public function unread(Character $character): int
    {
        if ($character->id === null) {
            return 0;
        }
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM lots_mail WHERE recipient_id = ? AND read_at IS NULL', [$character->id],
        );
    }

    public function message(Character $character, int $id): ?array
    {
        return $this->db->fetchAssociative(
            'SELECT id, sender_name, subject, body, posted_at, read_at, system_message FROM lots_mail WHERE recipient_id = ? AND id = ?',
            [$character->id, $id],
        ) ?: null;
    }

    public function markRead(Character $character, int $id): void
    {
        $this->db->executeStatement(
            'UPDATE lots_mail SET read_at = ? WHERE recipient_id = ? AND id = ? AND read_at IS NULL',
            [time(), $character->id, $id],
        );
    }

    public function send(Character $from, string $recipient, string $subject, string $body): ?string
    {
        $recipient = trim($recipient);
        $subject = trim($subject);
        $body = trim($body);
        if ($from->id === null || $from->account?->getId() === null || $recipient === '' || $subject === '' || $body === ''
            || !mb_check_encoding([$recipient, $subject, $body], 'UTF-8') || mb_strlen($recipient) > 50
            || mb_strlen($subject) > 70 || mb_strlen($body) > 1200 || preg_match('/\p{Cc}/u', $subject)
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)
        ) {
            return 'Enter a character name, a subject up to 70 characters, and a message up to 1,200 characters.';
        }
        $to = $this->db->fetchOne('SELECT id FROM `character` WHERE name = ? AND account_id IS NOT NULL', [$recipient]);
        if (!$to || (int) $to === $from->id) {
            return 'Choose another existing player character.';
        }
        return $this->db->transactional(function () use ($from, $to, $subject, $body): ?string {
            $ids = [(int) $from->id, (int) $to];
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                $account = $this->db->fetchOne('SELECT account_id FROM `character` WHERE id = ? FOR UPDATE', [$id]);
                if (!$account || ($id === $from->id && (int) $account !== $from->account->getId())) {
                    return 'Choose another existing player character.';
                }
            }
            $now = time();
            if ((int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM lots_mail WHERE sender_id = ? AND posted_at >= ?', [$from->id, $now - 60],
            ) >= 5) {
                return 'You’ve sent five notes this minute. Try again shortly.';
            }
            $this->db->insert('lots_mail', [
                'recipient_id' => (int) $to, 'sender_id' => $from->id, 'sender_name' => (string) $from->name,
                'subject' => $subject, 'body' => $body, 'posted_at' => $now, 'read_at' => null,
            ]);
            return null;
        });
    }

    public function notify(int $characterId, string $subject, string $text): void
    {
        $this->db->insert('lots_mail', [
            'recipient_id' => $characterId, 'sender_id' => null, 'sender_name' => 'Game notice',
            'subject' => $subject, 'body' => $text, 'posted_at' => time(), 'read_at' => null, 'system_message' => 1,
        ]);
    }
}

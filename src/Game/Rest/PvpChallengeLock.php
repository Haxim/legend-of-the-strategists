<?php
declare(strict_types=1);

namespace LotGD2\Game\Rest;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;

final readonly class PvpChallengeLock
{
    public const int SECONDS = 300;
    public const string WAITING = 'lots.challengeWaiting';

    public function __construct(private Connection $db)
    {
    }

    /** An active defender request and an attack start use the same character row lock. */
    public function lockTarget(int $target, int $attackerAccount): bool
    {
        return $this->db->fetchOne(
            'SELECT id FROM `character` WHERE id = ? AND account_id <> ? FOR UPDATE SKIP LOCKED',
            [$target, $attackerAccount],
        ) !== false;
    }

    public function reserve(int $target, int $attacker, int $now): bool
    {
        return $this->db->executeStatement(
            'UPDATE campaign_sleep SET challenger_id = ?, challenge_until = ?
             WHERE character_id = ? AND raided = 0 AND (challenge_until IS NULL OR challenge_until <= ?)',
            [$attacker, $now + self::SECONDS, $target, $now],
        ) === 1;
    }

    public function release(int $target, int $attacker, int $deadline): void
    {
        $this->db->executeStatement(
            'UPDATE campaign_sleep SET challenger_id = NULL, challenge_until = NULL
             WHERE character_id = ? AND challenger_id = ? AND challenge_until = ?',
            [$target, $attacker, $deadline],
        );
    }

    public function waitingStage(Character $defender, ?int $now = null): ?Stage
    {
        if ($defender->id === null) {
            return null;
        }
        $now ??= time();
        $row = $this->db->fetchAssociative(
            'SELECT challenger_id, challenge_until FROM campaign_sleep
             WHERE character_id = ? AND challenger_id IS NOT NULL AND challenge_until > ? FOR UPDATE',
            [$defender->id, $now],
        );
        if ($row === false) {
            return null;
        }
        // The attacker is only read for display. Do not lock their character from the defender side.
        $attacker = $this->db->fetchAssociative(
            'SELECT c.name, s.properties FROM `character` c LEFT JOIN stage s ON s.owner_id = c.id WHERE c.id = ?',
            [(int) $row['challenger_id']],
        );
        $properties = json_decode((string) ($attacker['properties'] ?? ''), true);
        $duel = $properties['lots.restDuel'] ?? null;
        $hp = ($duel['id'] ?? null) === $defender->id ? ($duel['hp'] ?? null) : null;
        $name = trim((string) ($attacker['name'] ?? '')) ?: 'A rival';
        $left = max(1, (int) ceil(((int) $row['challenge_until'] - $now) / 60));
        $text = sprintf('%s is challenging you. This character’s actions are paused until it ends, at most %d more %s.',
            $name, $left, $left === 1 ? 'minute' : 'minutes');
        if (is_int($hp)) {
            $text .= " Your credibility in the challenge: {$hp}.";
        }
        $text .= ' Refresh to check progress or pick another character.';
        // The wait screen is only a view; it never replaces the character's saved stage.
        return new Stage(owner: $defender, title: 'You’re being challenged', paragraphs: [
            new Paragraph(id: 'lots.rest.waiting', text: $text, kwargs: ['plainText' => true]),
        ], properties: [self::WAITING => true]);
    }
}

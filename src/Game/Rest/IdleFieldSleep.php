<?php
declare(strict_types=1);

namespace LotGD2\Game\Rest;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Presence\PlayerPresence;

/** Field sleepers are discoverable from their last activity, even with no request from their own client. */
final readonly class IdleFieldSleep
{
    public const string SHELTER = 'idle';
    public const int SECONDS = 900;
    public const int HUNT_WINDOW = 86400;

    private const string ELIGIBLE_IDLE = <<<'SQL'
            s.character_id IS NULL
            AND p.last_active BETWEEN ? AND ?
            AND target.account_id <> ?
            AND target.level >= ?
            AND JSON_VALUE(target.properties, '$."lotgd2.internal.lastNewDay"') > 0
            AND COALESCE(CAST(JSON_VALUE(target.properties, '$.health') AS SIGNED), target.level * 10) > 0
            AND COALESCE(JSON_VALUE(target.properties, '$."lots.restDayRaided"'), -1)
                <> JSON_VALUE(target.properties, '$."lotgd2.internal.lastNewDay"')
        SQL;

    public function __construct(
        private Connection $db,
        private PlayerPresence $presence,
        private HealthHandler $health,
        private NewDay $newDay,
    ) {
    }

    public function targets(Character $actor, ?int $now = null): array
    {
        if ($actor->level < CampaignRest::FIRST_PVP_LEVEL) {
            return [];
        }
        $now ??= time();
        $idle = self::ELIGIBLE_IDLE;
        $seconds = self::SECONDS;
        return $this->db->fetchAllAssociative(<<<SQL
            SELECT t.character_id, t.level, c.name
            FROM (
                SELECT s.character_id, s.level, s.started_at
                FROM campaign_sleep s
                WHERE s.account_id <> ? AND s.shelter IN ('fields', 'idle')
                    AND s.level >= ? AND s.started_at >= ? AND s.raided = 0
                    AND (s.challenge_until IS NULL OR s.challenge_until <= ?)
                UNION ALL
                SELECT p.character_id, target.level, p.last_active + {$seconds} AS started_at
                FROM character_presence p
                JOIN `character` target ON target.id = p.character_id
                JOIN stage st ON st.owner_id = target.id
                LEFT JOIN campaign_sleep s ON s.character_id = p.character_id
                WHERE {$idle}
            ) t JOIN `character` c ON c.id = t.character_id
            ORDER BY t.started_at DESC, t.character_id LIMIT 8
            SQL, [
                $actor->account->getId(), CampaignRest::minimumTargetLevel($actor->level), $now - self::HUNT_WINDOW, $now,
                ...$this->idleParameters($actor, $now),
            ]);
    }

    /** Persist a virtual sleeper only when challenged. Never overwrite a manual sleep row. */
    public function materialize(Character $actor, int $target, ?int $now = null): bool
    {
        if ($actor->level < CampaignRest::FIRST_PVP_LEVEL || $target === $actor->id) {
            return false;
        }
        if ($this->db->fetchOne('SELECT character_id FROM campaign_sleep WHERE character_id = ?', [$target]) !== false) {
            return true;
        }
        $now ??= time();
        if ($this->db->fetchOne('SELECT id FROM `character` WHERE id = ? AND account_id <> ? FOR UPDATE SKIP LOCKED',
            [$target, $actor->account->getId()]) === false) {
            return false;
        }
        // Recheck on a current read while the target and their presence are locked.
        $idle = self::ELIGIBLE_IDLE;
        $row = $this->db->fetchAssociative(<<<SQL
            SELECT target.account_id, target.level, p.last_active
            FROM character_presence p
            JOIN `character` target ON target.id = p.character_id
            JOIN stage st ON st.owner_id = target.id
            LEFT JOIN campaign_sleep s ON s.character_id = p.character_id
            WHERE p.character_id = ? AND {$idle}
            FOR UPDATE
            SQL, [$target, ...$this->idleParameters($actor, $now)]);
        if ($row === false) {
            return false;
        }
        $this->db->insert('campaign_sleep', [
            'character_id' => $target,
            'account_id' => (int) $row['account_id'],
            'level' => (int) $row['level'],
            'shelter' => self::SHELTER,
            'started_at' => (int) $row['last_active'] + self::SECONDS,
            'raid_loss' => 0,
            'raided' => 0,
        ]);
        return true;
    }

    /** Called inside the acting character's lock, on meaningful requests but not background polls. */
    public function arrive(Character $character, ?int $now = null): ?string
    {
        if ($character->id === null || $character->account?->getId() === null) {
            return null;
        }
        $now ??= time();
        $lastActive = $this->db->fetchOne('SELECT last_active FROM character_presence WHERE character_id = ? FOR UPDATE', [$character->id]);
        $this->presence->touch($character, $now, $this->newDay->cycleStart($now));
        if ($character->stage === null
            || in_array($character->stage->getProperty('lots.sleeping'), ['fields', 'room'], true)
            || !$this->health->isAlive($character)
            || (int) $character->getProperty(NewDay::LastNewDayProperty, 0) <= 0
        ) {
            return null;
        }
        $result = $this->db->fetchAssociative("SELECT raided, raid_loss FROM campaign_sleep WHERE character_id = ? AND shelter = 'idle' FOR UPDATE", [$character->id]);
        $loss = (int) ($result['raid_loss'] ?? 0);
        if ($result !== false) {
            $this->db->delete('campaign_sleep', ['character_id' => $character->id, 'shelter' => self::SHELTER]);
        }
        $raided = (int) ($result['raided'] ?? 0) === 1;
        if ($raided || $loss > 0) {
            $character->setProperty(CampaignRest::DAY_RAIDED, (int) $character->getProperty(NewDay::LastNewDayProperty, 0));
        }
        if ($loss > 0) {
            $oldHealth = $this->health->getHealth($character);
            $applied = min((int) $loss, max(0, $oldHealth - 1));
            $this->health->setHealth($character, $oldHealth - $applied);

            // An idle player resumes the exact encounter, not a fresh scene or an escape.
            $attachments = $character->stage->attachments ?? [];
            foreach ($attachments as $key => $attachment) {
                $battle = $attachment['data']['battleState'] ?? null;
                if ($battle instanceof BattleState && !$battle->isOver() && !$battle->exile) {
                    $updated = clone $battle;
                    $updated->goodGuy->health = min($updated->goodGuy->health, $oldHealth - $applied);
                    $attachments[$key]['data']['battleState'] = $updated;
                    $character->stage->attachments = $attachments;
                    break;
                }
            }
            return "You fell asleep in the fields while idle. A rival challenged you, and you lost {$applied} credibility.";
        }

        if ($raided) {
            return 'You fell asleep in the fields while idle. A rival beat you; your character mail has the result.';
        }

        return $result !== false || ($lastActive !== false && (int) $lastActive <= $now - self::SECONDS)
            ? 'You fell asleep in the fields while idle. You wake up undisturbed.'
            : null;
    }

    private function idleParameters(Character $actor, int $now): array
    {
        return [
            $now - self::HUNT_WINDOW - self::SECONDS, $now - self::SECONDS,
            $actor->account->getId(), CampaignRest::minimumTargetLevel($actor->level),
        ];
    }
}

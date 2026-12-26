<?php
declare(strict_types=1);

namespace LotGD2\Game\Presence;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Campaign\CampaignBus;

final readonly class PlayerPresence
{
    private const int ACTIVE_SECONDS = 900;
    private const int SLEEP_SECONDS = 86400;

    public function __construct(private Connection $db)
    {
    }

    public static function availableAt(Stage $stage): bool
    {
        return $stage->scene?->getProperty('lots.location') === 'village'
            && !isset($stage->actionGroups[CampaignRest::RIVAL_MENU])
            && !isset($stage->paragraphs[CampaignBus::DQ_VISIT])
            && !$stage->getProperty('lots.sleeping') && !$stage->getProperty('lots.restDuel');
    }

    public function touch(Character $character, int $now, int $cycleStart): void
    {
        if ($character->id === null) {
            return;
        }

        $this->db->executeStatement(
            'INSERT INTO character_presence (character_id, last_active) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE
                previous_active = IF(last_active < ? AND last_active <= VALUES(last_active), last_active, previous_active),
                last_active = GREATEST(last_active, VALUES(last_active))',
            [$character->id, $now, $cycleStart],
        );
    }

    /** Check the two most recent distinct activity cycles, even after today's arrival. */
    public function wasActiveBetween(Character $character, int $start, int $end): bool
    {
        if ($character->id === null) {
            return false;
        }

        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM character_presence WHERE character_id = ?
             AND ((last_active >= ? AND last_active < ?) OR (previous_active >= ? AND previous_active < ?))',
            [$character->id, $start, $end, $start, $end],
        );
    }

    /** @return list<array{name: string, level: int, status: string}> */
    public function list(): array
    {
        $now = time();
        $rows = $this->db->fetchAllAssociative(
            "SELECT c.name, c.level, CASE WHEN s.character_id IS NULL THEN 'active' ELSE 'asleep' END AS status
             FROM character_presence p
             INNER JOIN " . chr(96) . "character" . chr(96) . " c ON c.id = p.character_id
             LEFT JOIN campaign_sleep s ON s.character_id = c.id
             WHERE (s.character_id IS NULL AND p.last_active >= ?) OR s.started_at >= ?
             ORDER BY (s.character_id IS NOT NULL), p.last_active DESC, c.id ASC LIMIT 30",
            [$now - self::ACTIVE_SECONDS, $now - self::SLEEP_SECONDS],
        );

        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'], 'level' => (int) $row['level'], 'status' => $row['status'],
        ], $rows);
    }
}

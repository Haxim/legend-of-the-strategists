<?php
declare(strict_types=1);

namespace LotGD2\Game\Presence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Campaign\CampaignContent;

/** The public campaign register. Never includes account IDs, cash, tactics, mail or exact sleeping locations. */
final readonly class CampaignStandings
{
    public const string BiographyProperty = 'lots.publicBio';
    public const int BiographyLimit = 400;
    public const int WebPageSize = 25;
    public const int DiscordPageSize = 8;
    private const int ActiveSeconds = 900;
    private const int SleepSeconds = 86400;

    public function __construct(private Connection $db, private CampaignContent $content)
    {
    }

    public function page(Character $viewer, string $view = 'all', string $search = '', int $page = 1, int $size = self::WebPageSize, ?int $now = null): array
    {
        $now ??= time();
        $view = in_array($view, ['all', 'active', 'legends'], true) ? $view : 'all';
        $search = mb_check_encoding($search, 'UTF-8') ? mb_substr(trim($search), 0, 50) : '';
        $size = max(1, min(self::WebPageSize, $size));
        $rows = array_map(fn (array $r): array => $this->summary($r, $viewer, $now), $this->readRows());
        usort($rows, static fn (array $a, array $b): int =>
            [$b['victories'], $b['level'], $b['_xp']] <=> [$a['victories'], $a['level'], $a['_xp']]
            ?: strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
        $activeCount = 0;
        $legendCount = 0;
        $visible = [];
        foreach ($rows as $index => $row) {
            $activeCount += (int) $row['active'];
            $legendCount += (int) ($row['victories'] > 0);
            if (($view === 'active' && !$row['active']) || ($view === 'legends' && $row['victories'] === 0)
                || ($search !== '' && mb_stripos($row['name'], $search) === false)) {
                continue;
            }
            unset($row['_xp']);
            $visible[] = ['rank' => $index + 1] + $row;
        }
        $total = count($visible);
        $pages = max(1, (int) ceil($total / $size));
        $page = max(1, min($pages, $page));

        return [
            'players' => array_slice($visible, ($page - 1) * $size, $size),
            'total' => $total, 'allCount' => count($rows), 'activeCount' => $activeCount, 'legendCount' => $legendCount,
            'view' => $view, 'search' => $search, 'page' => $page, 'pages' => $pages,
            'first' => $total ? ($page - 1) * $size + 1 : 0, 'last' => min($total, $page * $size),
        ];
    }

    public function profile(Character $viewer, int $targetId, ?int $now = null): ?array
    {
        $row = $this->readRows($targetId)[0] ?? null;
        if ($row === null) {
            return null;
        }
        $result = $this->summary($row, $viewer, $now ?? time());
        unset($result['_xp']);
        $result['bio'] = mb_substr((string) $this->scalar($row['bio'] ?? null), 0, self::BiographyLimit);
        return $result;
    }

    private function readRows(?int $targetId = null): array
    {
        // JSON_EXTRACT is supported by both MariaDB and our SQLite test database.
        // Select only public fields; never transfer a character's private property document.
        $bio = $targetId !== null ? ', JSON_EXTRACT(c.properties, \'$."lots.publicBio"\') AS bio' : '';
        $where = $targetId === null ? '' : ' AND c.id = ?';
        return $this->db->fetchAllAssociative(
            'SELECT c.id, c.name, c.level,
                    JSON_EXTRACT(c.properties, \'$.dragonCounter\') AS victories,
                    JSON_EXTRACT(c.properties, \'$.experience\') AS xp,
                    JSON_EXTRACT(c.properties, \'$.race.name\') AS party,
                    JSON_EXTRACT(c.properties, \'$.health\') AS health,
                    p.last_active, s.started_at AS asleep_at' . $bio . '
             FROM `character` c
             LEFT JOIN character_presence p ON p.character_id = c.id
             LEFT JOIN campaign_sleep s ON s.character_id = c.id
             WHERE c.account_id IS NOT NULL' . $where, $targetId === null ? [] : [$targetId],
        );
    }

    private function summary(array $row, Character $viewer, int $now): array
    {
        $level = max(1, (int) $row['level']);
        $wins = max(0, (int) $this->scalar($row['victories']));
        $lastActive = $row['last_active'] === null ? null : (int) $row['last_active'];
        $sleeping = $row['asleep_at'] !== null && (int) $row['asleep_at'] >= $now - self::SleepSeconds;
        $active = !$sleeping && $lastActive !== null && $lastActive >= $now - self::ActiveSeconds;
        $exiled = (int) ($this->scalar($row['health']) ?? $level * 10) <= 0;
        $party = $this->scalar($row['party']);
        $parties = $this->content->table('parties.json');
        $alignment = array_find($parties, static fn (array $p): bool => $p['name'] === $party);
        return [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'level' => $level, 'victories' => $wins,
            'career' => $this->content->careerTitleForVictories($wins),
            'party' => $alignment['name'] ?? 'Unaligned', 'partyKey' => $alignment['id'] ?? 'none',
            'status' => $exiled ? 'exiled' : ($sleeping ? 'asleep' : ($active ? 'active' : 'offline')),
            'active' => $active, 'lastSeen' => $this->lastSeen($lastActive, $active, $now),
            'self' => (int) $row['id'] === $viewer->id, '_xp' => max(0, (int) $this->scalar($row['xp'])),
        ];
    }

    private function lastSeen(?int $timestamp, bool $active, int $now): string
    {
        if ($timestamp === null) {
            return 'Not yet';
        }
        if ($active) {
            return 'Now';
        }
        // Coarse calendar days in fixed UTC-06:00 Alberta time; never reveal precise presence.
        $days = max(0, intdiv($now - 21600, 86400) - intdiv($timestamp - 21600, 86400));
        return match ($days) {0 => 'Today', 1 => 'Yesterday', default => $days > 30 ? 'Over a month ago' : "$days days ago"};
    }

    private function scalar(mixed $value): mixed
    {
        // MariaDB returns quoted JSON strings where SQLite returns plain scalars.
        if ($this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform
            && is_string($value) && (str_starts_with($value, '"') || $value === 'null')) {
            $parsed = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $parsed;
            }
        }
        return $value;
    }
}

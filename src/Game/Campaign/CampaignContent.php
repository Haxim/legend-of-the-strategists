<?php
declare(strict_types=1);

namespace LotGD2\Game\Campaign;

use LotGD2\Entity\Battle\Fighter;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBagInterface;

final class CampaignContent
{
    private array $tables = [];

    public function __construct(
        private readonly HandlerRegistry $handlers,
        private readonly DiceBagInterface $dice,
    ) {
    }

    public function table(string $name): array
    {
        if (isset($this->tables[$name])) {
            return $this->tables[$name];
        }

        $path = dirname(__DIR__, 3) . '/lots-content-pack/' . $name;
        if (str_ends_with($name, '.json')) {
            return $this->tables[$name] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        }

        $file = new \SplFileObject($path);
        $file->setCsvControl("\t", '"', '');
        $file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY | \SplFileObject::DROP_NEW_LINE);
        $headers = $file->current();
        $rows = [];
        foreach ($file as $line => $values) {
            if ($line > 0 && $values !== false && $values !== [null]) {
                $rows[] = array_combine($headers, $values);
            }
        }

        return $this->tables[$name] = $rows;
    }

    public function location(string $key): ?array
    {
        return array_find($this->table('world.json')['locations'],
            static fn (array $row): bool => $row['upstream_key'] === $key);
    }

    public function liveLocationCopy(?string $key): ?array
    {
        $location = $key === null ? null : $this->location($key);
        return ($location['live_scene_copy'] ?? false) ? $location : null;
    }

    public function event(string $key): ?array
    {
        return array_find($this->table('events.json'), static fn (array $row): bool => $row['id'] === $key);
    }

    public function victories(Character $character): int
    {
        return max(0, $this->handlers->get(DragonCounterHandler::class)->getDragonCounter($character));
    }

    public function campaign(Character $character): array
    {
        $campaigns = $this->table('campaigns.json');
        return $campaigns[min($this->victories($character), count($campaigns) - 1)];
    }

    public function careerTitle(Character $character): string
    {
        return $this->careerTitleForVictories($this->victories($character));
    }

    public function careerTitleForVictories(int $victories): string
    {
        $titles = $this->table('titles.tsv');
        return $titles[min(max(0, $victories), count($titles) - 1)]['title'];
    }

    public function stock(Character $character, string $type): array
    {
        $set = $this->campaign($character)['equipment_set'];
        $rows = array_filter($this->table('equipment.tsv'), static fn (array $row): bool =>
            (int) $row['minimum_victories'] === $set && $row['type'] === $type
        );

        return array_values(array_map(static fn (array $row): array => [
            'id' => $row['id'], 'name' => $row['name'], 'strength' => (int) $row['strength'], 'price' => (int) $row['price'],
        ], $rows));
    }

    /** Base XP for an ordinary same-level Wilderness win, before special or random bonuses. */
    public function typicalWildernessXp(Character $character): int
    {
        return $this->typicalWildernessReward($character, 'experience');
    }

    /** Base money for an ordinary same-level Wilderness win. */
    public function typicalWildernessMoney(Character $character): int
    {
        return $this->typicalWildernessReward($character, 'money');
    }

    private function typicalWildernessReward(Character $character, string $field): int
    {
        $level = max(1, min(16, $character->level));
        $wins = $this->victories($character);
        $distance = PHP_INT_MAX;
        $rewards = [];
        foreach ($this->table('opponents.tsv') as $row) {
            if ((int) $row['forest'] !== 1 || (int) $row['minimum_victories'] > $wins || (int) $row['level'] > 16) {
                continue;
            }
            $delta = abs((int) $row['level'] - $level);
            if ($delta < $distance) {
                $distance = $delta;
                $rewards = [];
            }
            if ($delta === $distance) {
                $rewards[] = (int) $row[$field];
            }
        }
        sort($rewards, SORT_NUMERIC);
        return max(1, $rewards[intdiv(count($rewards), 2)] ?? 1);
    }

    /** @return list<Fighter> */
    public function encounter(Character $character, int $difficulty, string $area = 'forest'): array
    {
        $victories = $this->victories($character);
        $level = $character->level;
        $pool = array_filter($this->table('opponents.tsv'), static fn (array $row): bool =>
            (int) $row[$area] === 1 && (int) $row['minimum_victories'] <= $victories && (int) $row['level'] <= 16
        );
        if (!$pool) {
            return [];
        }
        if ($area === 'graveyard') {
            $row = $this->dice->pick($pool)[0];
            [$attack, $defense] = $this->exileCombatStats($character);
            $range = max(2, (int) ceil($level / 1.5 + 1.5 * sqrt($victories)));
            $row['attack'] = max(2, $attack - $this->dice->pseudoBell(2, $range));
            $row['defence'] = max(2, $defense - $this->dice->pseudoBell(2, $range));
            $row['credibility'] = $level * 5 + 50 + 2 * $victories;
            $row['level'] = $level;
            return [$this->fighter($row)];
        }

        $high = $level + $difficulty;
        if ($this->dice->pseudoBell(0, 2) === 1) {
            $high += (int) ($this->dice->pseudoBell(1, 5) === 1) - (int) ($this->dice->pseudoBell(1, 3) === 1);
        }
        $low = $high;
        $count = 1;
        if ($victories >= 10 && $level > 1 && $this->dice->pseudoBell(1, 100) <= 25) {
            $count = $this->dice->pseudoBell(2, 3);
            if ($difficulty < 0) {
                $count -= $this->dice->pseudoBell(0, 3);
                $low -= $this->dice->pseudoBell(1, 2);
            } elseif ($difficulty > 0) {
                $count += $this->dice->pseudoBell(1, 2);
                $high += $this->dice->pseudoBell(0, 1);
                $low = $high - 1;
            }
            $count = max(1, min($level, $count));
        }
        $high = min(16, max(1, $high));
        $low = min($high, max(1, $count > 1 ? $low : $high));
        $eligible = array_filter($pool, static fn (array $row): bool => (int) $row['level'] >= $low && (int) $row['level'] <= $high);
        if (!$eligible) {
            $distance = min(array_map(static fn (array $row): int => abs((int) $row['level'] - $high), $pool));
            $eligible = array_filter($pool, static fn (array $row): bool => abs((int) $row['level'] - $high) === $distance);
        }
        $group = [];
        foreach ($this->dice->pick($eligible, min($count, count($eligible))) as $row) {
            $bonus = $this->allocate($character, .25 + $victories / 1000);
            $premium = 1 + max(.01, (30 - round(sqrt($victories) / 2)) / 1000) * ($bonus[0] + $bonus[1]) + .001 * $bonus[2];
            $difficultyMultiplier = $difficulty > 0 ? 1.1 : 1;
            $row['money'] = (int) round((int) $row['money'] * $premium * $difficultyMultiplier);
            $row['experience'] = (int) round((int) $row['experience'] * $premium * $difficultyMultiplier);
            $group[] = $this->fighter($row, $bonus);
        }
        return $group;
    }

    /** @return array{int,int} */
    public function exileCombatStats(Character $character): array
    {
        // A newly exiled campaigner should not face the opponent's stat floor
        // with only their 1/1 starter stats. Apply this only to spirit combat.
        $stats = $this->handlers->get(StatsHandler::class);
        $minimum = 4 + intdiv(max(0, $character->level - 1), 2);
        return [max($minimum, $stats->getTotalAttack($character)), max($minimum, $stats->getTotalDefense($character))];
    }

    public function mentor(Character $character): ?Fighter
    {
        $row = $this->table('mentors.tsv')[$character->level - 1] ?? null;
        if ($row === null) {
            return null;
        }
        return $this->fighter($row, $this->allocate($character, .33));
    }

    public function boss(Character $character): Fighter
    {
        $campaign = $this->campaign($character);
        return $this->fighter([
            'name' => $campaign['final_opponent'], 'signature_tactic' => $campaign['signature_tactic'],
            'level' => 17, 'credibility' => 300, 'attack' => 45, 'defence' => 25,
            'victory_text' => $campaign['victory_text'], 'defeat_text' => $campaign['defeat_text'],
        ], $this->allocate($character, .75));
    }

    private function allocate(Character $character, float $factor): array
    {
        $choices = array_count_values(array_column($this->handlers->get(DragonCounterHandler::class)->getChoices($character), 'choice'));
        $health = $this->handlers->get(HealthHandler::class)->getMaxHealth($character);
        $modifier = ($choices['strength'] ?? 0) + ($choices['defense'] ?? 0)
            + .3 * (($choices['str'] ?? 0) + ($choices['dex'] ?? 0) + ($choices['con'] ?? 0) + ($choices['int'] ?? 0))
            + .2 * ($choices['wis'] ?? 0) + (int) (($health - $character->level * 10) / 5);
        $points = max(0, (int) round($modifier * $factor));
        $attack = $this->dice->pseudoBell(0, $points);
        $defence = $this->dice->pseudoBell(0, $points - $attack);
        return [$attack, $defence, 5 * ($points - $attack - $defence)];
    }

    private function fighter(array $row, array $bonus = [0, 0, 0]): Fighter
    {
        return new Fighter(
            name: $row['name'], level: (int) $row['level'], weapon: $row['signature_tactic'],
            health: (int) $row['credibility'] + $bonus[2], attack: (int) $row['attack'] + $bonus[0],
            defense: (int) $row['defence'] + $bonus[1],
            gold: (int) ($row['money'] ?? 0), experience: (int) ($row['experience'] ?? 0),
            textDefeated: $row['victory_text'], textLost: $row['defeat_text'],
        );
    }
}

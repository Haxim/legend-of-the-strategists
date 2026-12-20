<?php
declare(strict_types=1);

namespace LotGD2\Game\Rest;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Stage\ActionService;

class CampaignRest
{
    private const string OP = 'lots.rest';
    private const string DAY_RAIDED = 'lots.restDayRaided';
    private const string DAY_ATTACK = 'lots.restDayAttack';
    private const int RAID_WINDOW = 86400;

    public function __construct(
        private readonly Connection $db,
        private readonly HealthHandler $health,
        private readonly StatsHandler $stats,
        private readonly DiceBagInterface $dice,
        private readonly ActionService $actions,
    ) {
    }

    public function isSleeping(Stage $stage): bool
    {
        return in_array($stage->getProperty('lots.sleeping'), ['fields', 'room'], true);
    }

    // Called after normal scene rendering, or once for a saved pre-feature stage.
    public function addActions(Stage $stage): bool
    {
        if ($stage->getProperty('lots.restMenu') || $stage->attachments || !isset($stage->actionGroups[ActionGroup::EMPTY])
            || !in_array($this->location($stage), ['village', 'inn'], true)
            || $stage->owner?->id === null || $stage->owner->account?->getId() === null
            || $this->health->getHealth($stage->owner) <= 0
        ) {
            return false;
        }

        $stage->setProperty('lots.restMenu', true);
        if ($this->location($stage) === 'village') {
            $this->offer($stage, 'Sleep in the fields', 'confirm-fields');
            $this->offer($stage, 'Look for sleepers in the fields', 'list-fields');
        } else {
            if ($this->roomPaid($stage->owner)) {
                $this->offer($stage, 'Sleep in your room', 'confirm-room');
            }
            $this->offer($stage, 'Break into a room', 'list-room');
        }

        return true;
    }

    // GameLoop locks the acting character and wraps these operations in a transaction.
    public function handle(Stage $stage, Action $action): ?string
    {
        $character = $stage->owner;
        $op = $action->getParameter(self::OP);
        if ($this->isSleeping($stage)) {
            if ($op !== 'wake') {
                return 'You are asleep.';
            }
            $loss = $this->db->fetchOne('SELECT raid_loss FROM campaign_sleep WHERE character_id = ? FOR UPDATE', [$character->id]);
            $this->db->delete('campaign_sleep', ['character_id' => $character->id]);
            $stage->setProperty('lots.sleeping', false);
            if ((int) $loss > 0) {
                $character->setProperty(self::DAY_RAIDED, $this->day($character));
                $applied = min((int) $loss, max(0, $this->health->getHealth($character) - 1));
                $this->health->setHealth($character, $this->health->getHealth($character) - $applied);
                return "A rival challenged you while you slept. You lost {$applied} credibility.";
            }
            return 'You wake up undisturbed.';
        }

        [$kind, $place] = array_pad(explode('-', (string) $op, 2), 2, '');
        if ($character?->id === null || $character->account?->getId() === null
            || $this->health->getHealth($character) <= 0 || $stage->attachments
            || !in_array($place, ['fields', 'room'], true)
            || $this->location($stage) !== ($place === 'room' ? 'inn' : 'village')
        ) {
            return null;
        }

        if ($kind === 'sleep') {
            if ($place === 'room' && !$this->roomPaid($character)) {
                return 'You need a room for this news cycle first.';
            }
            $this->db->insert('campaign_sleep', [
                'character_id' => $character->id,
                'account_id' => $character->account->getId(),
                'level' => $character->level,
                'shelter' => $place,
                'started_at' => time(),
                'raid_loss' => 0,
                'raided' => (int) ($character->getProperty(self::DAY_RAIDED) === $this->day($character)),
            ]);
            $stage->setProperty('lots.sleeping', $place);
            return null;
        }

        if ($kind === 'raid') {
            return $this->raid($character, $place, (int) $action->getParameter('lots.restTarget'));
        }

        return null;
    }

    public function present(Stage $stage, Action $action, ?string $notice): void
    {
        $op = (string) $action->getParameter(self::OP);
        $character = $stage->owner;
        [$kind, $place] = array_pad(explode('-', $op, 2), 2, '');
        if ($kind === 'sleep' && $this->isSleeping($stage)) {
            $stage->clear();
            $this->actions->resetActionGroups($stage);
            $stage->title = $place === 'room' ? "Asleep at Chester’s" : 'Asleep in the Fields';
            $this->say($stage, $place === 'room'
                ? 'You turn in. Chester keeps an eye on the hallway.'
                : 'You turn in under the open sky. Anyone nearby can see you.');
            $this->offer($stage, 'Wake up', 'wake');
            return;
        }

        if ($notice !== null) {
            $this->say($stage, $notice);
        }

        if ($kind === 'confirm') {
            $this->say($stage, $place === 'room'
                ? 'A paid room makes it harder for rivals to get to you, not impossible. Sleeping doesn’t refill turns.'
                : 'Sleeping here is free, but nearby rivals can challenge you. Sleeping doesn’t refill turns.');
            $this->offer($stage, 'Go to sleep', 'sleep-' . $place);
        } elseif ($kind === 'list') {
            if (!$this->canRaid($character)) {
                $this->say($stage, 'You need a turn and an unused raid for this news cycle.');
            } else {
                $targets = $this->db->fetchAllAssociative(
                    'SELECT r.character_id, r.level, c.name FROM campaign_sleep r JOIN ' . chr(96) . 'character' . chr(96) . ' c ON c.id = r.character_id
                    WHERE r.account_id <> ? AND r.shelter = ? AND r.level BETWEEN ? AND ?
                    AND r.started_at >= ? AND r.raided = 0 ORDER BY r.started_at DESC, r.character_id LIMIT 8',
                    [$character->account->getId(), $place, $character->level - 1, $character->level + 1, time() - self::RAID_WINDOW],
                );
                $this->say($stage, $targets === [] ? 'No eligible rivals are asleep here.'
                    : 'A challenge costs one turn. You can try once per news cycle.');
                foreach ($targets as $target) {
                    $name = preg_replace('/[^\p{L}\p{N}\p{M} ._-]/u', '', $target['name']) ?: 'Rival';
                    $this->offer($stage, sprintf('Challenge %s (Lv %d)', mb_substr($name, 0, 26), $target['level']),
                        'raid-' . $place, (int) $target['character_id']);
                }
            }
        }

        $this->addActions($stage);
    }

    private function raid(Character $character, string $place, int $target): string
    {
        if (!$this->canRaid($character)) {
            return 'You need a turn and an unused raid for this news cycle.';
        }
        $row = $this->db->fetchAssociative(
            'SELECT account_id, level, shelter, started_at, raided FROM campaign_sleep WHERE character_id = ? FOR UPDATE',
            [$target],
        );
        if (!$row || (int) $row['account_id'] === $character->account->getId()
            || $row['shelter'] !== $place || abs($character->level - (int) $row['level']) > 1
            || (int) $row['started_at'] < time() - self::RAID_WINDOW || (int) $row['raided'] !== 0
        ) {
            return 'That rival is no longer available. No turn spent.';
        }

        $character->setProperty(self::DAY_ATTACK, $this->day($character));
        $this->health->setTurns($character, $this->health->getTurns($character) - 1);
        if (!$this->dice->chance($place === 'room' ? 30 : 70)) {
            $loss = min(3, max(0, $this->health->getHealth($character) - 1));
            $this->health->setHealth($character, $this->health->getHealth($character) - $loss);
            return ($place === 'room' ? 'Chester catches you. “Wrong room. Wrong floor. Wrong idea.”'
                : 'The rival’s campaign team runs you off.') . " You lost {$loss} credibility.";
        }

        $loss = min(10, (int) $row['level'] + 2);
        $this->db->update('campaign_sleep', ['raided' => 1, 'raid_loss' => $loss], ['character_id' => $target]);
        $xp = 5 * (int) $row['level'];
        $this->stats->addExperience($character, $xp);
        return "You caught a rival off guard and earned {$xp} experience. They’ll lose credibility when they wake.";
    }

    private function canRaid(Character $character): bool
    {
        return $character->getProperty(self::DAY_ATTACK) !== $this->day($character) && $this->health->getTurns($character) > 0;
    }

    private function roomPaid(Character $character): bool
    {
        return $character->getProperty('lots.roomDay') === $this->day($character);
    }

    private function day(Character $character): int
    {
        return (int) $character->getProperty(NewDay::LastNewDayProperty, 0);
    }

    private function location(Stage $stage): ?string
    {
        return $stage->scene?->getProperty('lots.location');
    }

    private function offer(Stage $stage, string $title, string $op, ?int $target = null): void
    {
        $parameters = [self::OP => $op];
        if ($target !== null) {
            $parameters['lots.restTarget'] = $target;
        }
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, $title, $parameters));
    }

    private function say(Stage $stage, string $text): void
    {
        $stage->addParagraph(new Paragraph(id: 'lots.rest.message', text: $text));
    }
}

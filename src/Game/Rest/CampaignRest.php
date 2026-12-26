<?php
declare(strict_types=1);

namespace LotGD2\Game\Rest;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Security\PatronRoomAccess;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Game\Social\MorningBriefing;

class CampaignRest
{
    private const string OP = 'lots.rest';
    private const string QUICK_SLEEP = 'lots.rest.quick';
    private const string FIELD_SEARCH = 'lots.rest.list-fields';
    public const string RIVAL_MENU = 'lots.rest.rivalMenu';
    public const int FIRST_PVP_LEVEL = 4;
    public const string DAY_RAIDED = 'lots.restDayRaided';
    private const string DAY_ATTACK = 'lots.restDayAttack';
    private const string ATTACK_COUNT = 'lots.restAttacksUsed';
    public const int ATTEMPTS_PER_CYCLE = 3;
    private const int RAID_WINDOW = 86400;
    private const string DUEL = 'lots.restDuel';

    public function __construct(
        private readonly Connection $db,
        private readonly HealthHandler $health,
        private readonly StatsHandler $stats,
        private readonly DiceBagInterface $dice,
        private readonly ActionService $actions,
        private readonly WealthHandler $wealth,
        private readonly CharacterRepository $characters,
        private readonly PvpOutcome $pvpOutcome,
        private readonly ?MorningBriefing $briefing = null,
        private readonly ?IdleFieldSleep $idle = null,
        private readonly ?PvpChallengeLock $challengeLock = null,
    ) {
    }

    public function isSleeping(Stage $stage): bool
    {
        return in_array($stage->getProperty('lots.sleeping'), ['fields', 'room'], true);
    }

    public function isDueling(Stage $stage): bool
    {
        return is_array($stage->getProperty(self::DUEL));
    }

    // Called after normal scene rendering, or once for a saved pre-feature stage.
    public function addActions(Stage $stage): bool
    {
        if (isset($stage->actionGroups[self::RIVAL_MENU]) || PatronRoomAccess::isInside($stage) || PoliticalInnTemplate::isTalkingShop($stage) || $this->isDueling($stage) || $stage->attachments || !isset($stage->actionGroups[ActionGroup::EMPTY])
            || !in_array($this->location($stage), ['village', 'inn'], true)
            || $stage->owner?->id === null || $stage->owner->account?->getId() === null
            || $this->health->getHealth($stage->owner) <= 0
        ) {
            return false;
        }

        if ($this->location($stage) === 'inn' && !PoliticalInnTemplate::isChesterMenu($stage)) {
            return false;
        }

        if ($stage->getProperty('lots.restMenu') === 3) {
            return $this->location($stage) === 'village' && $this->placeFieldSearch($stage);
        }

        // Replace old saved confirmation links with the one-step sleep control.
        if (in_array($stage->getProperty('lots.restMenu'), [true, 2], true)) {
            $group = $stage->actionGroups[ActionGroup::EMPTY];
            $group->setActions(array_filter($group->getActions(),
                static fn (Action $action): bool => $action->getParameter(self::OP) === null));
            $stage->addActionGroup($group);
        }
        $stage->setProperty('lots.restMenu', 3);
        if ($this->location($stage) === 'village') {
            $this->offerSleep($stage, 'Sleep in the fields', 'fields');
            $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, 'Look for sleepers in the fields',
                [self::OP => 'list-fields'], reference: self::FIELD_SEARCH));
            $this->placeFieldSearch($stage);
        } else {
            if ($this->roomPaid($stage->owner)) {
                $this->offerSleep($stage, 'Sleep in your room', 'room');
            }
            $this->offer($stage, 'Ask Chester for the room keys', 'list-room');
        }

        return true;
    }

    private function placeFieldSearch(Stage $stage): bool
    {
        $ungrouped = $stage->actionGroups[ActionGroup::EMPTY];
        $search = array_find($ungrouped->getActions(),
            static fn (Action $action): bool => $action->getParameter(self::OP) === 'list-fields');
        if ($search === null) {
            return false;
        }
        foreach ($stage->actionGroups as $group) {
            if ($group === $ungrouped || $group->getActionByReference('lots.location.forest') === null) {
                continue;
            }
            $search->reference = self::FIELD_SEARCH;
            $ungrouped->setActions(array_filter($ungrouped->getActions(),
                static fn (Action $action): bool => $action !== $search));
            $ordered = [];
            foreach ($group->getActions() as $action) {
                $ordered[] = $action;
                if ($action->reference === 'lots.location.forest') {
                    $ordered[] = $search;
                }
            }
            $group->setActions($ordered);
            return true;
        }
        return false;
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
            return $this->wake($stage);
        }

        if ($this->isDueling($stage)) {
            return $this->duelRound($stage, (string) $op);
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
            return $this->startDuel($stage, $place, (int) $action->getParameter('lots.restTarget'));
        }

        return null;
    }

    /** Run under the same character lock as a PvP challenge. */
    public function wake(Stage $stage): ?string
    {
        if (!$this->isSleeping($stage)) {
            return null;
        }
        $character = $stage->owner;
        $result = $this->db->fetchAssociative('SELECT raided, raid_loss FROM campaign_sleep WHERE character_id = ? FOR UPDATE', [$character->id]);
        $loss = (int) ($result['raid_loss'] ?? 0);
        $this->db->delete('campaign_sleep', ['character_id' => $character->id]);
        $stage->setProperty('lots.sleeping', false);
        if ((int) ($result['raided'] ?? 0) === 1 || $loss > 0) {
            $character->setProperty(self::DAY_RAIDED, $this->day($character));
        }
        if ($loss > 0) {
            $applied = min($loss, max(0, $this->health->getHealth($character) - 1));
            $this->health->setHealth($character, $this->health->getHealth($character) - $applied);
            return "A rival challenged you while you slept. You lost {$applied} credibility.";
        }
        return (int) ($result['raided'] ?? 0) === 1
            ? 'A rival beat you while you slept. Your character mail has the result.'
            : 'You wake up undisturbed.';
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
                : ($character->level < self::FIRST_PVP_LEVEL
                    ? 'You turn in under the open sky. You are protected from player fights until level 4.'
                    : 'You turn in under the open sky. If a rival defeats you, you lose experience and any money on hand.'));
            $this->offer($stage, 'Wake up', 'wake');
            return;
        }

        if ($this->isDueling($stage)) {
            $this->showDuel($stage, $notice);
            return;
        }

        if ($kind === 'duel' && !$this->health->isAlive($character)) {
            $stage->clear();
            $this->actions->resetActionGroups($stage);
            $stage->title = 'Political Exile';
            $this->say($stage, $notice ?? 'You lost the challenge and are in political exile.');
            if (($scene = $this->pvpOutcome->purgatory()) !== null) {
                $stage->addAction(ActionGroup::EMPTY, new Action($scene, 'Enter Political Purgatory'));
            }
            return;
        }

        if ($notice !== null) {
            $this->say($stage, $notice);
        }

        if ($kind === 'list') {
            $this->beginRivalView($stage, $place === 'room' ? 'Chester’s Room Keys' : 'Sleeping Rivals');
            if ($character->level < self::FIRST_PVP_LEVEL) {
                $this->say($stage, 'Player fights unlock at level 4. Characters below level 4 cannot be challenged.');
            } elseif (!$this->canRaid($character)) {
                $this->say($stage, 'You have already used all three player fights this news cycle.');
            } elseif ($place === 'room' && $this->wealth->getGold($character) < $this->bribe($character)) {
                $this->say($stage, 'Chester taps the ledger. “The room keys are ' . $this->bribe($character) . ' money. Cash.”');
            } else {
                $targets = ($place === 'fields' ? $this->idle?->targets($character) : null) ?? $this->db->fetchAllAssociative(
                    'SELECT r.character_id, r.level, c.name FROM campaign_sleep r JOIN ' . chr(96) . 'character' . chr(96) . ' c ON c.id = r.character_id
                    WHERE r.account_id <> ? AND r.shelter = ? AND r.level >= ?
                    AND r.started_at >= ? AND r.raided = 0 AND (r.challenge_until IS NULL OR r.challenge_until <= ?)
                    ORDER BY r.started_at DESC, r.character_id',
                    [$character->account->getId(), $place, self::minimumTargetLevel($character->level), time() - self::RAID_WINDOW, time()],
                );
                $this->say($stage, $targets === [] ? 'No eligible rivals are asleep here. You can return and check again later.'
                    : ($place === 'room'
                        ? 'Chester sets down the keys. “' . $this->bribe($character) . ' money if you use them. I didn’t see you.”'
                        : 'It costs nothing to challenge a rival in the fields.')
                    . ' Choose a rival from the menu.'
                    . sprintf(' PvP attempts left this news cycle: %d.', self::ATTEMPTS_PER_CYCLE - $this->attacksUsed($character))
                    . ' Win to take their cash on hand and earn experience. Lose and you lose experience and go into political exile.');
                foreach ($targets as $target) {
                    $name = $this->displayName($target['name']);
                    $stage->addAction(self::RIVAL_MENU, new Action($stage->scene,
                        sprintf('Challenge %s (Lv %d)', $name, $target['level']),
                        [self::OP => 'raid-' . $place, 'lots.restTarget' => (int) $target['character_id']]));
                }
            }
            $this->returnFromRivalView($stage);
            return;
        }

        if ($kind === 'duel' || $kind === 'raid') {
            $this->beginRivalView($stage, 'Player Fight Result');
            $this->say($stage, $notice ?? 'The challenge has ended.');
            $this->returnFromRivalView($stage);
            return;
        }

        $this->addActions($stage);
    }

    private function beginRivalView(Stage $stage, string $title): void
    {
        $stage->clear();
        $this->actions->resetActionGroups($stage);
        $stage->title = $title;
        $stage->addActionGroup(new ActionGroup(self::RIVAL_MENU, $title === 'Player Fight Result' ? 'Navigation' : 'Eligible rivals'));
    }

    private function returnFromRivalView(Stage $stage): void
    {
        $room = $this->location($stage) === 'inn';
        $stage->addAction(self::RIVAL_MENU, new Action($stage->scene,
            $room ? 'Return to Chester' : 'Return to the Public Square',
            $room ? [self::OP => 'return-room', 'hospitality' => 'chester'] : [self::OP => 'return-fields']));
    }

    private function startDuel(Stage $stage, string $place, int $target): string
    {
        $character = $stage->owner;
        if ($character->level < self::FIRST_PVP_LEVEL) {
            return 'Player fights unlock at level 4. No money or player fight spent.';
        }
        if (!$this->canRaid($character)) {
            return 'You have already used all three player fights this news cycle.';
        }
        if ($place === 'room' && $this->wealth->getGold($character) < $this->bribe($character)) {
            return 'You cannot afford Chester’s keys.';
        }
        if ($this->challengeLock !== null && !$this->challengeLock->lockTarget($target, $character->account->getId())) {
            return 'That rival is no longer available. No money or player fight spent.';
        }
        if ($place === 'fields' && $this->idle !== null && !$this->idle->materialize($character, $target)) {
            return 'That rival is no longer available. No money or player fight spent.';
        }
        $tooLow = false;
        $row = $this->availableSleeper($character, $place, $target, $tooLow);
        $rival = $row ? $this->characters->find($target) : null;
        if ($tooLow || ($rival !== null && $rival->level < self::minimumTargetLevel($character->level))) {
            return $place === 'room' ? 'No. Pick on someone your own size.'
                : 'Your campaign manager pulls you aside. “Punching down is lousy optics.”';
        }
        if (!$row || !$rival
            || $this->health->getHealth($rival) <= 0
        ) {
            return 'That rival is no longer available. No money or player fight spent.';
        }

        $began = time();
        if ($this->challengeLock !== null && !$this->challengeLock->reserve($target, $character->id, $began)) {
            return 'That rival is already being challenged. No money or player fight spent.';
        }

        if ($place === 'room') {
            $this->wealth->removeGold($character, $this->bribe($character));
        }
        $used = $this->attacksUsed($character) + 1;
        $character->setProperty(self::DAY_ATTACK, $this->day($character));
        $character->setProperty(self::ATTACK_COUNT, $used);
        $stage->setProperty(self::DUEL, [
            'id' => $target, 'sleepSince' => (int) $row['started_at'], 'shelter' => $place,
            'began' => $began, 'name' => $this->displayName($rival->name), 'level' => $rival->level,
            // LORD-style offline defence: recover to at least full health for this fight only.
            'hp' => max($this->health->getHealth($rival), $this->health->getMaxHealth($rival)),
            'max' => $this->health->getMaxHealth($rival),
            'round' => 0, 'exchanges' => [],
            'attack' => $this->stats->getTotalAttack($rival), 'defense' => $this->stats->getTotalDefense($rival),
            'skill' => $rival->level > $character->level && $character->getProperty(SpecialtyHandler::MainSpecialtyProperty) !== null,
        ]);
        return $place === 'room' ? 'Chester pockets the money. “Those keys never left the bar.”' : 'You challenge a sleeping rival in the fields.';
    }

    private function duelRound(Stage $stage, string $op): string
    {
        $character = $stage->owner;
        $duel = $stage->getProperty(self::DUEL);
        $deadline = (int) $duel['began'] + PvpChallengeLock::SECONDS;
        if ($op === 'duel-flee') {
            $this->challengeLock?->release($duel['id'], $character->id, $deadline);
            $stage->setProperty(self::DUEL, false);
            return 'You back out. That PvP attempt is spent.';
        }
        if (!in_array($op, ['duel-attack', 'duel-skill'], true)) {
            return 'Finish the player fight first.';
        }
        if ($deadline > time() && $this->challengeLock !== null
            && !$this->challengeLock->lockTarget($duel['id'], $character->account->getId())
        ) {
            return 'The challenge is updating. Try the action again.';
        }
        $row = $deadline > time()
            ? $this->availableSleeper($character, $duel['shelter'], $duel['id']) : null;
        if (!$row || (int) $row['started_at'] !== $duel['sleepSince']
            || ($this->challengeLock !== null && ((int) ($row['challenger_id'] ?? 0) !== $character->id
                || (int) ($row['challenge_until'] ?? 0) !== $deadline || time() >= $deadline))
        ) {
            $this->challengeLock?->release($duel['id'], $character->id, $deadline);
            $stage->setProperty(self::DUEL, false);
            return 'The rival is gone or the challenge expired.';
        }
        if ($op === 'duel-skill' && !$duel['skill']) {
            return 'You have already used that manoeuvre.';
        }

        $attack = $this->stats->getTotalAttack($character);
        if ($op === 'duel-skill') {
            $attack += max(2, $character->level);
            $duel['skill'] = false;
        }
        $hit = $this->damage($attack, $duel['defense']);
        $duel['hp'] -= $hit;
        if ($duel['hp'] <= 0) {
            $stage->setProperty(self::DUEL, false);
            $rewards = $this->pvpOutcome->attackerWin($character, $duel['id']);
            $this->challengeLock?->release($duel['id'], $character->id, $deadline);
            if ($rewards === null) {
                return 'The rival is no longer available. No reward was paid.';
            }
            $this->db->update('campaign_sleep', ['raided' => 1, 'raid_loss' => 0], ['character_id' => $duel['id']]);
            $this->briefing?->duel($character, $duel['name'], true, $duel['shelter'] === 'room');
            return sprintf('You won the player fight and earned %d experience. You took %d Money from your rival’s cash on hand. They lost %d experience.',
                $rewards['xp'], $rewards['cash'], $rewards['defenderLoss']);
        }

        $counter = $this->damage($duel['attack'], $this->stats->getTotalDefense($character));
        $hp = $this->health->getHealth($character);
        $this->health->setHealth($character, max(0, $hp - $counter));
        if ($counter >= $hp) {
            $loss = $this->pvpOutcome->attackerLoss($character, $duel['id']);
            $this->challengeLock?->release($duel['id'], $character->id, $deadline);
            $stage->setProperty(self::DUEL, false);
            $this->briefing?->duel($character, $duel['name'], false, $duel['shelter'] === 'room');
            return sprintf('Your rival wins. You lose %d experience. Your credibility runs out, and you are sent into political exile.', $loss);
        }
        $duel['round'] = (int) ($duel['round'] ?? 0) + 1;
        $message = "Your argument lands for {$hit}; their reply costs you {$counter} credibility.";
        $duel['exchanges'][] = ['round' => $duel['round'], 'message' => $message];
        $stage->setProperty(self::DUEL, $duel);
        return $message;
    }

    private function damage(int $attack, int $defense): int
    {
        return max(1, $attack + $this->dice->throw(6) - intdiv(max(0, $defense), 2));
    }

    private function showDuel(Stage $stage, ?string $notice): void
    {
        $duel = $stage->getProperty(self::DUEL);
        $stage->clear();
        $this->actions->resetActionGroups($stage);
        $stage->title = 'Player Fight';
        $this->say($stage, ($notice === null ? '' : $notice . ' ') . $duel['name'] . ' has ' . $duel['hp'] . ' credibility left.');
        $this->offer($stage, 'Attack', 'duel-attack');
        if ($duel['skill']) {
            $this->offer($stage, 'Use campaign manoeuvre', 'duel-skill');
        }
        $this->offer($stage, 'Withdraw', 'duel-flee');
    }

    private function availableSleeper(Character $character, string $place, int $target, ?bool &$tooLow = null): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT account_id, level, shelter, started_at, raided, challenger_id, challenge_until FROM campaign_sleep WHERE character_id = ? FOR UPDATE',
            [$target],
        );
        if (!$row || (int) $row['account_id'] === $character->account->getId()
            || ($row['shelter'] !== $place && !($place === 'fields' && $row['shelter'] === IdleFieldSleep::SHELTER))
            || $character->level < self::FIRST_PVP_LEVEL
            || (int) $row['started_at'] < time() - self::RAID_WINDOW || (int) $row['raided'] !== 0
        ) {
            return null;
        }

        $tooLow = (int) $row['level'] < self::minimumTargetLevel($character->level);
        return $tooLow ? null : $row;
    }

    private function displayName(?string $name): string
    {
        return mb_substr(preg_replace('/[^\p{L}\p{N}\p{M} ._-]/u', '', $name ?? '') ?: 'Rival', 0, 26);
    }

    private function bribe(Character $character): int
    {
        return 4 * PoliticalInnTemplate::roomPrice($character->level);
    }

    public static function minimumTargetLevel(int $attackerLevel): int
    {
        return max(self::FIRST_PVP_LEVEL, $attackerLevel - 1);
    }

    private function canRaid(Character $character): bool
    {
        return $this->attacksUsed($character) < self::ATTEMPTS_PER_CYCLE;
    }

    private function attacksUsed(Character $character): int
    {
        return $character->getProperty(self::DAY_ATTACK) === $this->day($character)
            ? max(1, (int) $character->getProperty(self::ATTACK_COUNT, 1))
            : 0;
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

    private function offerSleep(Stage $stage, string $title, string $place): void
    {
        $group = new ActionGroup(self::QUICK_SLEEP, 'Rest & Leave', -50);
        $group->addAction(new Action($stage->scene, $title, [self::OP => 'sleep-' . $place],
            reference: 'lots.rest.sleep'));
        $stage->addActionGroup($group);
    }

    private function offer(Stage $stage, string $title, string $op, ?int $target = null): void
    {
        $parameters = [self::OP => $op];
        if ($target !== null) {
            $parameters['lots.restTarget'] = $target;
        }
        $reference = match ($op) {
            'duel-attack' => Battle::FightActionAttack,
            'duel-flee' => Battle::FightActionFlee,
            default => null,
        };
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, $title, $parameters, reference: $reference));
    }

    private function say(Stage $stage, string $text): void
    {
        $stage->addParagraph(new Paragraph(id: 'lots.rest.message', text: $text));
    }
}

<?php
declare(strict_types=1);
namespace LotGD2\Game\Social;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Event\SimpleStageParameterEvent;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\Battle\BattleStateStatusEnum;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class MorningBriefing
{
    public const int PAGE_SIZE = 15;
    public const int MAX_ENTRIES = 30;

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function recent(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, kind, story, posted_at FROM lots_briefing ORDER BY id DESC LIMIT ' . self::MAX_ENTRIES);
    }

    public static function formatTimestamp(int $timestamp): string
    {
        // Alberta Time is UTC−06:00 year-round, even on hosts with older timezone data.
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone('-06:00'))
            ->format('M j H:i') . ' ABT';
    }

    public function victory(Character $character, int $wins): void
    {
        $this->record($character, 'victory', "{$character->name} won a campaign. Election wins: {$wins}.");
    }

    public function comeback(Character $character): void
    {
        $this->record($character, 'comeback', "{$character->name} returned from political exile.");
    }

    public function duel(Character $challenger, string $rival, bool $won, bool $room): void
    {
        if ($challenger->id === null || $challenger->account?->getId() === null) {
            return;
        }
        $where = $room ? 'at Chester’s' : 'in the fields';
        $name = $challenger->name;
        $this->record($challenger, 'pvp', $won ? "{$name} defeated {$rival} {$where}."
            : "{$rival} held off a challenge from {$name} {$where}.");
    }

    #[AsEventListener(Battle::OnFightEnds, priority: -100)]
    public function onFightEnds(SimpleStageParameterEvent $event): void
    {
        $location = $event->scene->getProperty('lots.location');
        $battle = $event->params['battleState'] ?? null;
        if (!$battle instanceof BattleState || $battle->exile || !in_array($location, ['forest', 'dragon'], true)) {
            return;
        }
        $character = $event->character;
        $name = $character->name;
        $rival = $battle->badGuy->name;
        if ($battle->result === BattleStateStatusEnum::BadGuyWon) {
            $this->record($character, 'defeat', "{$name} lost to {$rival} and fell into political exile.");
        } elseif ($location === 'forest' && $battle->result === BattleStateStatusEnum::GoodGuyWon
            && $battle->badGuy->level >= $character->level + 2) {
            $this->record($character, 'upset', "{$name} beat the higher-level {$rival} in the Wilderness.");
        }
    }

    private function record(Character $character, string $kind, string $story): void
    {
        if ($character->id === null || $character->account?->getId() === null) {
            return;
        }
        $this->db->insert('lots_briefing', [
            'kind' => $kind, 'story' => mb_substr($story, 0, 240), 'posted_at' => time(),
        ]);
    }
}

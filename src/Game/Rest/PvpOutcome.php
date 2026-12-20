<?php
declare(strict_types=1);

namespace LotGD2\Game\Rest;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Repository\SceneRepository;

final readonly class PvpOutcome
{
    public function __construct(
        private EntityManagerInterface $em,
        private WealthHandler $wealth,
        private StatsHandler $stats,
        private CharacterMail $mail,
        private SceneRepository $scenes,
    ) {
    }

    /** Called only by the fight's final round while the defender and challenge row are locked. */
    public function attackerWin(Character $attacker, int $target): ?array
    {
        $defender = $this->lockedDefender($target);
        if ($defender === null) {
            return null;
        }
        $cash = max(0, $this->wealth->getGold($defender));
        if ($cash > 0) {
            $this->wealth->setGold($defender, 0);
            $this->wealth->addGold($attacker, $cash);
        }
        // Classic LotGD awards 10% of the loser's XP and adjusts an attacker win
        // by ten percent of that award per level of difference.
        $defenderXp = max(0, $this->stats->getExperience($defender));
        $base = $attacker->level >= 15 ? 0 : (int) round($defenderXp * 0.10);
        $xp = $base + (int) round($base * ($defender->level - $attacker->level) / 10);
        $defenderLoss = (int) round($defenderXp * 0.05);
        $this->stats->setExperience($defender, $defenderXp - $defenderLoss);
        $this->stats->addExperience($attacker, $xp);
        $this->mail->notify($target, 'You lost a player challenge', sprintf(
            'A rival beat you while you were asleep. You lost %d experience and %d Money you had on hand. Your War Chest, credibility and turns are untouched.',
            $defenderLoss,
            $cash,
        ));

        return ['cash' => $cash, 'xp' => $xp, 'defenderLoss' => $defenderLoss];
    }

    /** A losing challenger loses 15% of their XP; the defender earns 10% of the original XP. */
    public function attackerLoss(Character $attacker, int $target): int
    {
        $before = max(0, $this->stats->getExperience($attacker));
        $after = (int) round($before * 0.85);
        $this->stats->setExperience($attacker, $after);
        if (($defender = $this->lockedDefender($target)) !== null) {
            $earned = $defender->level >= 15 ? 0 : (int) round($before * 0.10);
            $this->stats->addExperience($defender, $earned);
            $this->mail->notify($target, 'You won a player challenge', sprintf(
                'You fought off a rival while you were asleep and earned %d experience.',
                $earned,
            ));
        }

        return $before - $after;
    }

    private function lockedDefender(int $target): ?Character
    {
        $defender = $this->em->find(Character::class, $target);
        if (!$defender instanceof Character) {
            return null;
        }

        $this->em->refresh($defender, LockMode::PESSIMISTIC_WRITE);

        return $defender;
    }

    public function purgatory(): ?Scene
    {
        return array_find($this->scenes->findByTag('lots.graveyard'),
            static fn (Scene $scene): bool => $scene->getProperty('lots.location') === 'graveyard');
    }
}

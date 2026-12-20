<?php
declare(strict_types=1);

namespace LotGD2\Game\Rest;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Game\Campaign\CampaignContent;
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
        private CampaignContent $content,
        private CharacterMail $mail,
        private SceneRepository $scenes,
    ) {
    }

    /** Called only by the fight's final round while the defender and challenge row are locked. */
    public function attackerWin(Character $attacker, int $target): ?array
    {
        $defender = $this->em->find(Character::class, $target);
        if (!$defender instanceof Character) {
            return null;
        }
        $this->em->refresh($defender, LockMode::PESSIMISTIC_WRITE);
        $cash = max(0, $this->wealth->getGold($defender));
        if ($cash > 0) {
            $this->wealth->setGold($defender, 0);
            $this->wealth->addGold($attacker, $cash);
        }
        $xp = 3 * $this->content->typicalWildernessXp($attacker);
        $this->stats->addExperience($attacker, $xp);
        $this->mail->notify($target, 'You lost a player challenge', sprintf(
            'A rival beat you while you were asleep and took %d Money you had on hand. Your War Chest, credibility and turns are untouched.',
            $cash,
        ));

        return ['cash' => $cash, 'xp' => $xp];
    }

    public function purgatory(): ?Scene
    {
        return array_find($this->scenes->findByTag('lots.graveyard'),
            static fn (Scene $scene): bool => $scene->getProperty('lots.location') === 'graveyard');
    }
}

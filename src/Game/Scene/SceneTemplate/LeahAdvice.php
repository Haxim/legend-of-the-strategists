<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Social\PodcastReleases;
use LotGD2\Repository\SceneRepository;

final readonly class LeahAdvice
{
    public function __construct(
        private CampaignContent $content,
        private HealthHandler $health,
        private StatsHandler $stats,
        private EquipmentHandler $equipment,
        private WealthHandler $wealth,
        private SceneRepository $scenes,
        private ?PodcastReleases $podcasts = null,
    ) {
    }

    public function render(Stage $stage, Character $character): void
    {
        [$key, $text] = $this->nextMove($character);
        $stage->addParagraph(new Paragraph(id: 'lots.inn.leah', text: $text, kwargs: ['plainText' => true]));
        if ($this->health->isAlive($character)) {
            $this->podcasts?->leah($stage, $character);
        }
        if ($key === null) {
            return;
        }

        // Only link to an existing game location; never buy, heal or start a fight on the player's behalf.
        $scene = array_find($this->scenes->findByTag('lots.' . $key),
            static fn (Scene $scene): bool => $scene->getProperty('lots.location') === $key);
        if ($scene !== null) {
            $label = $this->content->location($key)['name'] ?? $scene->title;
            $stage->addAction(ActionGroup::EMPTY, new Action($scene, $label, reference: 'lots.location.' . $key));
        }
    }

    /** @return array{?string, string} */
    private function nextMove(Character $character): array
    {
        $hp = $this->health->getHealth($character);
        if (!$this->health->isAlive($character)) {
            return [null, 'Leah shakes her head. “Get yourself out of political exile first. Then we can talk about what comes next.”'];
        }
        if (2 * $hp <= $this->health->getMaxHealth($character)) {
            return ['healer', sprintf('Leah checks where you’re at. “You’re down to %d credibility. Go see Annalise at Crisis Management before you pick another fight.”', $hp)];
        }

        $xp = $this->stats->getExperience($character);
        $required = $this->stats->getRequiredExperience($character);
        $trained = $character->getProperty(TrainingTemplate::SeenMasterProperty, false);
        if ($character->level < 15 && !$trained && $required !== null && $xp >= $required) {
            return ['training', '“You’ve already got the experience. I’d go see Zain at Campaign Training before heading back out. Winning the mentor challenge gets you to the next level.”'];
        }

        if ($upgrade = $this->affordableUpgrade($character)) {
            return $upgrade === 'weapons'
                ? ['weapons', '“You’ve got enough for a stronger offensive tactic. I’d go see Carter before you pick another fight.”']
                : ['armors', '“You can afford a stronger defensive tactic. I’d see Shannon before you head back out.”'];
        }

        if ($character->level >= 15) {
            return ['dragon', '“You’ve made it to the final challenge. You don’t have another level to train for. If you feel ready, that’s where I’d go.”'];
        }
        if ($this->health->getTurns($character) <= 0) {
            return [null, '“You’re out of Wilderness turns. I’d call it a day. Sleeping won’t give you extra turns before the next news cycle.”'];
        }
        if ($trained && $required !== null && $xp >= $required) {
            return ['forest', '“You’ve already tried your mentor this news cycle. You can use the turns you have left in the Wilderness, then go back to training next cycle.”'];
        }
        return ['forest', '“I’d take another fight in the Wilderness. If you’re having trouble, pick an easy argument. Get the experience first, then go back to training.”'];
    }

    private function affordableUpgrade(Character $character): ?string
    {
        $cash = $this->wealth->getGold($character);
        $best = null;
        $bestPrice = PHP_INT_MAX;
        foreach ([['armors', 'defensive', EquipmentHandler::ArmorSlot],
            ['weapons', 'offensive', EquipmentHandler::WeaponSlot]] as [$key, $type, $slot]) {
            $current = $this->equipment->getItemInSlot($character, $slot);
            foreach ($this->content->stock($character, $type) as $item) {
                // A listed price the player can cover is an upgrade they can afford even before trade-in.
                if ($item['price'] <= $cash && $item['price'] < $bestPrice
                    && $item['strength'] > ($current?->getStrength() ?? 0)) {
                    $bestPrice = $item['price'];
                    $best = $key;
                }
            }
        }
        return $best;
    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Repository\CharacterRepository;

final readonly class RivalDossiers
{
    private const int Price = 20;
    private const int PageSize = 5;
    private const int MaxPage = 1000;
    private const string CycleProperty = 'lots.dossierCycle';

    public function __construct(
        private CharacterRepository $characters,
        private WealthHandler $wealth,
        private EquipmentHandler $equipment,
        private CampaignContent $content,
    ) {
    }

    public function render(Stage $stage, Action $action): void
    {
        $viewer = $stage->owner;
        $account = $viewer->account?->getId();
        if ($stage->scene?->getProperty('lots.location') !== 'stalkinghorse' || $account === null) {
            return;
        }

        $this->offer($stage, 'Research a rival (' . self::Price . ' money)', 'dossiers');
        $operation = $action->getParameter('lots.discovery');
        if ($operation === 'dossiers') {
            $page = $action->getParameter('lots.dossierPage');
            $this->listRivals($stage, $account, is_int($page) ? max(0, min(self::MaxPage, $page)) : 0);
        } elseif ($operation === 'quote-dossier' || $operation === 'buy-dossier') {
            $id = $action->getParameter('lots.dossierTarget');
            $target = is_int($id) && $id > 0 ? $this->characters->findDossierRival($account, $id) : null;
            if ($target === null) {
                $this->describe($stage, '“Ah. Well, that information is no longer current, so I wouldn’t make a decision based on it.”' . "\n\nYou were not charged.");
                return;
            }
            $name = $this->plainLabel($target->name);
            if (($blocked = $this->unavailable($viewer)) !== null) {
                $this->describe($stage, $blocked);
                return;
            }

            if ($operation === 'quote-dossier') {
                $this->describe($stage,
                    '“Well, good strategy comes from good analysis, and good analysis is only possible with good data.”'
                    . "\n\nCorey offers you {{ name }}’s public campaign record and equipped tactics for " . self::Price . ' money.',
                    ['name' => $name]);
                $this->offer($stage, 'Buy dossier (' . self::Price . ' money)', 'buy-dossier', ['lots.dossierTarget' => $id]);
                return;
            }

            $record = [
                'name' => $name,
                'career' => $this->plainLabel($this->content->careerTitle($target)),
                'level' => $target->level,
                'wins' => $this->content->victories($target),
                'offense' => $this->plainLabel($this->equipment->getItemInSlot($target, EquipmentHandler::WeaponSlot)?->getName(), 'None equipped'),
                'defense' => $this->plainLabel($this->equipment->getItemInSlot($target, EquipmentHandler::ArmorSlot)?->getName(), 'None equipped'),
            ];
            $this->wealth->removeGold($viewer, self::Price);
            $viewer->setProperty(self::CycleProperty, $this->cycle($viewer));
            $this->describe($stage, '“Now, what you do with that information is an entirely different question.”'
                . "\n\n{{ name }} · {{ career }} · Level {{ level }} · {{ wins }} campaign victories."
                . "\n\nOffensive tactic: {{ offense }}\nDefensive tactic: {{ defense }}"
                . "\n\nYou paid " . self::Price . ' money.', $record);
        }
    }

    private function listRivals(Stage $stage, int $account, int $page): void
    {
        if (($blocked = $this->unavailable($stage->owner)) !== null) {
            $this->describe($stage, $blocked);
            return;
        }

        $rows = $this->characters->listDossierRivals($account, $page * self::PageSize, self::PageSize + 1);
        $this->describe($stage, $rows === []
            ? '“There is, at the moment, remarkably little to analyze.”'
            : '“Before you decide what to do about somebody, it would probably be helpful to know something about them. I’ve pulled together some publicly available information.”'
                . "\n\nYou can purchase one dossier per news cycle.");
        foreach (array_slice($rows, 0, self::PageSize) as $rival) {
            $name = $this->plainLabel($rival['name'], maxLength: 40);
            $this->offer($stage, sprintf('%s (Lv %d)', $name, $rival['level']), 'quote-dossier', ['lots.dossierTarget' => (int) $rival['id']]);
        }
        if ($page > 0) {
            $this->offer($stage, 'Previous rivals', 'dossiers', ['lots.dossierPage' => $page - 1]);
        }
        if (count($rows) > self::PageSize && $page < self::MaxPage) {
            $this->offer($stage, 'More rivals', 'dossiers', ['lots.dossierPage' => $page + 1]);
        }
    }

    private function unavailable(Character $viewer): ?string
    {
        if ($viewer->getProperty(self::CycleProperty) === $this->cycle($viewer)) {
            return '“I think you probably have enough information to make a decision at this point.”' . "\n\nYou’ve already purchased a dossier this news cycle.";
        }
        if ($this->wealth->getGold($viewer) < self::Price) {
            return '“Well, we have a resource allocation problem.”' . "\n\nYou need " . self::Price . ' money to purchase a dossier.';
        }

        return null;
    }

    private function cycle(Character $character): int
    {
        return (int) $character->getProperty(NewDay::LastNewDayProperty, 0);
    }

    private function plainLabel(?string $value, string $fallback = 'Unnamed rival', int $maxLength = 120): string
    {
        // Paragraphs use the classic colour parser and are rendered twice. Keep
        // player-entered labels as text, never formatting or template markup.
        $value = trim(preg_replace('/[\p{C}{}<>' . chr(96) . ']+/u', '', $value ?? '') ?? '');
        return mb_substr($value !== '' ? $value : $fallback, 0, $maxLength);
    }

    private function offer(Stage $stage, string $title, string $operation, array $parameters = []): void
    {
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, $title, ['lots.discovery' => $operation] + $parameters));
    }

    private function describe(Stage $stage, string $text, array $context = []): void
    {
        $stage->addParagraph(new Paragraph(id: 'lots.discovery.dossier', text: $text, context: $context));
    }
}

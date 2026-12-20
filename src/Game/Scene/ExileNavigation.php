<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use LotGD2\Repository\SceneRepository;

final readonly class ExileNavigation
{
    public function __construct(private HealthHandler $health, private SceneRepository $scenes) {}

    public static function permitsDestination(Character $character, ?string $origin, ?string $target): bool
    {
        return $target === 'graveyard' || ($origin === 'graveyard' && $target === 'resurrection'
            && (int) $character->getProperty(PoliticalWorldTemplate::FAVOUR, 0) >= PoliticalWorldTemplate::COMEBACK_COST);
    }

    public function restricted(Stage $stage): bool
    {
        return $this->isRestricted($stage->owner, $stage->scene);
    }

    public function permitsConnection(Character $character, Scene $origin, ?Scene $target): bool
    {
        return !$this->isRestricted($character, $origin)
            || self::permitsDestination($character, $origin->getProperty('lots.location'), $target?->getProperty('lots.location'));
    }

    private function isRestricted(Character $character, ?Scene $origin): bool
    {
        return $origin !== null
            && ($origin->getProperty('lots.location') !== null || $origin->getProperty('lots.event') !== null)
            && !$this->health->isAlive($character);
    }

    public function permits(Stage $stage, Action $action): bool
    {
        if (!$this->restricted($stage)) {
            return true;
        }
        return $this->permitsRestricted($stage, $action);
    }

    private function destination(Action $action): ?Scene
    {
        return $action->sceneId === null ? null : $this->scenes->find($action->sceneId);
    }

    private function permitsRestricted(Stage $stage, Action $action): bool
    {
        return self::permitsDestination($stage->owner,
            $stage->scene?->getProperty('lots.location'), $this->destination($action)?->getProperty('lots.location'));
    }

    /** Remove ordinary town actions from new and already-saved defeat screens. */
    public function sanitize(Stage $stage): bool
    {
        if (!$this->restricted($stage)) {
            return false;
        }
        $changed = false;
        $alreadyInPurgatory = $stage->scene->getProperty('lots.location') === 'graveyard';
        $hasPurgatoryRoute = $alreadyInPurgatory;
        foreach ($stage->actionGroups as $group) {
            $allowed = [];
            foreach ($group->getActions() as $action) {
                $target = $this->destination($action)?->getProperty('lots.location');
                if (self::permitsDestination($stage->owner, $stage->scene->getProperty('lots.location'), $target)) {
                    $allowed[] = $action;
                    $hasPurgatoryRoute = $hasPurgatoryRoute || ($target === 'graveyard' && $group->getId() !== ActionGroup::HIDDEN);
                }
            }
            if (count($allowed) !== count($group->getActions())) {
                $group->setActions($allowed);
                $changed = true;
            }
        }
        if (!$hasPurgatoryRoute) {
            $purgatory = array_find($this->scenes->findByTag('lots.graveyard'),
                static fn (Scene $scene): bool => $scene->getProperty('lots.location') === 'graveyard');
            if ($purgatory !== null) {
                if (!isset($stage->actionGroups[ActionGroup::EMPTY])) {
                    $stage->addActionGroup(new ActionGroup(id: ActionGroup::EMPTY, title: 'Others'));
                }
                $stage->addAction(ActionGroup::EMPTY, new Action($purgatory, 'Enter Political Purgatory'));
                $changed = true;
            }
        }
        return $changed;
    }
}

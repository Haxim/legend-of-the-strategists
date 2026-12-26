<?php
declare(strict_types=1);

namespace LotGD2\Game\Campaign;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Scene\SpecialService;

final readonly class CampaignBus
{
    public const int MIN_LEVEL = 12;
    public const int PRICE = 8000;
    private const string GROUP = 'lots.bus.actions';
    private const string ACTION = 'lots.bus';
    private const string OWNED = 'lots.busCampaign';
    private const string LAST_TRIP = 'lots.busLastTrip';
    private const string TAVERN_FOUND = 'lots.busFoundTavern';
    private const string DQ_FOUND = 'lots.busFoundDq';
    public const string DQ_VISIT = 'lots.busDqVisit';

    public function __construct(
        private HealthHandler $health,
        private WealthHandler $wealth,
        private SpecialService $specials,
    ) {
    }

    private static function campaign(Character $character): int
    {
        return (int) $character->getProperty(DragonCounterHandler::CounterPropertyName, 0);
    }

    public static function owns(Character $character): bool
    {
        return $character->getProperty(self::OWNED) === self::campaign($character);
    }

    public static function discover(Character $character, string $stop): void
    {
        if ($stop === 'stalkinghorse' || $stop === 'dq') {
            $character->setProperty($stop === 'stalkinghorse' ? self::TAVERN_FOUND : self::DQ_FOUND, true);
        }
    }

    private function atDistrict(Stage $stage): bool
    {
        return $stage->scene?->getProperty('lots.location') === 'village'
            && !isset($stage->actionGroups[CampaignRest::RIVAL_MENU])
            && !isset($stage->paragraphs[self::DQ_VISIT])
            && !$stage->getProperty('lots.sleeping') && !$stage->getProperty('lots.restDuel')
            && $stage->owner !== null && $this->health->isAlive($stage->owner);
    }

    /** @return array<string, string> */
    private function options(Stage $stage): array
    {
        if (!$this->atDistrict($stage)) {
            return [];
        }
        $character = $stage->owner;
        if (!self::owns($character)) {
            return $character->level >= self::MIN_LEVEL ? ['buy' => sprintf('Buy Campaign Bus (%s Money)', number_format(self::PRICE))] : [];
        }
        $cycle = $character->getProperty(NewDay::LastNewDayProperty);
        if ($cycle === null || $character->getProperty(self::LAST_TRIP) === $cycle) {
            return [];
        }
        $options = [];
        if ($character->getProperty(self::DQ_FOUND) || EmergencyEndorsement::wasFound($character)) {
            $options['dq'] = 'Drive to Centre Street Dairy Queen';
        }
        if ($character->getProperty(self::TAVERN_FOUND)) {
            $options['stalkinghorse'] = 'Drive to Stalkinghorse Tavern';
        }
        return $options;
    }

    public function sync(Stage $stage): bool
    {
        $options = $this->options($stage);
        $existing = $stage->actionGroups[self::GROUP] ?? null;
        if ($existing === null && $options === []) {
            return false;
        }
        $actual = [];
        foreach ($existing?->getActions() ?? [] as $action) {
            $actual[$action->getParameter(self::ACTION)] = $action->title;
        }
        if ($existing !== null && $options === $actual) {
            return false;
        }
        if ($options === []) {
            $groups = $stage->actionGroups;
            unset($groups[self::GROUP]);
            $stage->actionGroups = $groups;
        } else {
            $group = new ActionGroup(self::GROUP, 'Campaign Bus', 95);
            foreach ($options as $operation => $title) {
                $group->addAction(new Action($stage->scene, $title, [self::ACTION => $operation]));
            }
            $stage->addActionGroup($group);
        }
        return true;
    }

    /** Process a bus action under the game loop's existing character lock. */
    public function handle(Stage $stage, Action $action): bool
    {
        $operation = $action->getParameter(self::ACTION);
        if ($operation === null) {
            return false;
        }
        if (!is_string($operation) || !isset($this->options($stage)[$operation])) {
            $this->sync($stage);
            return true;
        }
        $character = $stage->owner;
        if ($operation === 'buy') {
            if ($this->wealth->getGold($character) >= self::PRICE) {
                $this->wealth->addGold($character, -self::PRICE);
                $character->setProperty(self::OWNED, self::campaign($character));
                $this->notice($stage, 'You bought a Campaign Bus. It adds +1 defence until your next campaign win. Take one trip per news cycle to a stop you’ve discovered on foot.');
            } else {
                $this->notice($stage, sprintf('The Campaign Bus costs %s Money. You don’t have enough on hand.', number_format(self::PRICE)));
            }
            $this->sync($stage);
            return true;
        }

        $cycle = $character->getProperty(NewDay::LastNewDayProperty);
        if ($operation === 'stalkinghorse') {
            if (!$this->specials->visitDiscovery($stage, 'stalkinghorse', byBus: true)) {
                $this->notice($stage, 'The route to Stalkinghorse is unavailable. You haven’t used your trip.');
                return true;
            }
        } else {
            $stage->clear();
            $stage->addActionGroup(new ActionGroup(ActionGroup::EMPTY));
            $this->specials->showDairyQueen($stage, EmergencyEndorsement::find($character), byBus: true);
        }
        $character->setProperty(self::LAST_TRIP, $cycle);
        return true;
    }

    private function notice(Stage $stage, string $message): void
    {
        $stage->addParagraph(new Paragraph(id: 'lots.bus.notice', text: $message));
    }
}

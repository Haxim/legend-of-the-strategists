<?php
declare(strict_types=1);

namespace LotGD2\Game\Campaign;

use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Battle\CurrentCharacterFighter;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\GameTime\NewDay;

final class EmergencyEndorsement
{
    public const string Held = 'lots.emergencyEndorsement';
    private const string DiscoveryDay = 'lots.emergencyEndorsementFoundDay';

    public static function find(Character $character): bool
    {
        $day = $character->getProperty(NewDay::LastNewDayProperty, 0);
        if ($character->getProperty(self::Held) === true || $character->getProperty(self::DiscoveryDay) === $day) {
            return false;
        }
        $character->setProperty(self::Held, true);
        $character->setProperty(self::DiscoveryDay, $day);
        return true;
    }

    public static function wasFound(Character $character): bool
    {
        return $character->getProperty(self::DiscoveryDay) !== null;
    }

    public static function rescue(BattleState $battle): bool
    {
        $character = $battle->character;
        if (!$battle->allowsEmergencyEndorsement || $battle->exile || $battle->goodGuy->health > 0
            || !($battle->goodGuy instanceof CurrentCharacterFighter) || $character?->getProperty(self::Held) !== true
        ) {
            return false;
        }

        $character->setProperty(self::Held, false);
        $battle->goodGuy->health = max(1, (int) ceil($battle->goodGuy->maxHealth / 4));
        $battle->endorsementUsedThisRound = true;
        return true;
    }
}

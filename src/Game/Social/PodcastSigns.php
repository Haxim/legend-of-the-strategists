<?php
declare(strict_types=1);

namespace LotGD2\Game\Social;

use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Security\PatronRoomAccess;

/** Read-only scene decoration shared by the web game and Discord. */
final class PodcastSigns
{
    // Show links published by https://network.thestrategists.ca/.
    private const array STRATEGISTS = [
        'title' => 'The Strategists',
        'url' => 'https://podcasts.apple.com/ca/podcast/the-strategists/id1514440943',
    ];
    private const array BALANCE_OF_POWER = [
        'title' => 'Balance of Power',
        'url' => 'https://podcasts.apple.com/ca/podcast/balance-of-power/id1876456828',
    ];
    private const array MINISTRY_OF_PODCASTS = [
        'title' => 'Ministry of Podcasts',
        'url' => 'https://podcasts.apple.com/ca/podcast/ministry-of-podcasts/id1896704843',
    ];

    /** @return list<array{label: string, shows: list<array{title: string, url: string}>}> */
    public static function forStage(Stage $stage): array
    {
        if ($stage->getProperty('lots.sleeping') || $stage->getProperty('lots.restDuel')
            || PatronRoomAccess::isInside($stage) || PoliticalInnTemplate::isTalkingShop($stage)) {
            return [];
        }

        return match ($stage->scene?->getProperty('lots.location')) {
            'village' => [[
                'label' => 'Public Square noticeboard',
                'shows' => [self::STRATEGISTS, self::BALANCE_OF_POWER, self::MINISTRY_OF_PODCASTS],
            ]],
            'inn' => [
                ['label' => 'Sign behind Chester’s bar', 'shows' => [self::STRATEGISTS]],
                ['label' => 'Flyer beside Leah’s booth', 'shows' => [self::BALANCE_OF_POWER]],
            ],
            'stalkinghorse' => [[
                'label' => 'Poster at Stalkinghorse Tavern',
                'shows' => [self::MINISTRY_OF_PODCASTS],
            ]],
            default => [],
        };
    }
}

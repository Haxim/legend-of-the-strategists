<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneAttachment;

use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Handler\EquipmentHandler;

final readonly class DiscordShopComparison
{
    public function __construct(private EquipmentHandler $equipment)
    {
    }

    /**
     * @return array{
     *   equipped: array{name: string, stat: string, bonus: int},
     *   offers: array<string, array{name: string, bonus: int, delta: int, net: int}>
     * }|null
     */
    public function forStage(Stage $stage): ?array
    {
        $slot = match ($stage->scene?->getProperty('lots.location')) {
            'weapons' => EquipmentHandler::WeaponSlot,
            'armors' => EquipmentHandler::ArmorSlot,
            default => null,
        };
        if ($slot === null) {
            return null;
        }

        foreach ($stage->attachments ?? [] as $attachment) {
            if (($attachment['attachment']->attachmentClass ?? null) !== SimpleShopAttachment::class) {
                continue;
            }
            $config = $attachment['config'] ?? [];
            if (!is_array($config['stockActionIds'] ?? null)) {
                continue;
            }
            $item = $this->equipment->getItemInSlot($stage->owner, $slot);
            $bonus = $item?->getStrength() ?? 0;
            $offers = [];
            foreach ($config['stockActionIds'] as $index => $actionId) {
                $stock = $config['inventory'][$index] ?? null;
                if (!is_array($stock)) {
                    continue;
                }
                $offers[$actionId] = [
                    'name' => $stock['name'],
                    'bonus' => $stock['strength'],
                    'delta' => $stock['strength'] - $bonus,
                    'net' => $stock['price'] - $config['tradeIn'],
                ];
            }

            return [
                'equipped' => [
                    'name' => $item?->getName() ?? 'None',
                    'stat' => $slot === EquipmentHandler::ArmorSlot ? 'Defence' : 'Attack',
                    'bonus' => $bonus,
                ],
                'offers' => $offers,
            ];
        }

        return null;
    }
}

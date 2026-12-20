<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use Doctrine\ORM\EntityNotFoundException;
use LotGD2\Attribute\TemplateType;
use LotGD2\Entity\Action;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Character\EquipmentItem;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Form\Scene\SceneTemplate\SimpleShopTemplateType;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Scene\SceneAttachment\SimpleShopAttachment;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @phpstan-type SimpleShopItem array{name: string, price: int, strength: int}
 * @phpstan-type SimpleShopConfiguration array{
 *     type: "armor"|"weapon",
 *     items: SimpleShopItem[],
 *     text: array{
 *         peruse: string,
 *         itemNotFound: string,
 *         buy: string,
 *         notEnoughGold: string,
 *     },
 * }
 * @implements SceneTemplateInterface<SimpleShopConfiguration>
 */
#[Autoconfigure(public: true)]
#[TemplateType(SimpleShopTemplateType::class)]
class SimpleShopTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    const string ActionGroupShop = "lotgd.actionGroup.shop";
    const array Paragraph = [
        "peruse" => "lotgd2_paragraph_simpleShop_peruse",
        "buy" => "lotgd2_paragraph_simpleShop_buy",
        "boughtItemNotFound" => "lotgd2_paragraph_simpleShop_boughtItemNotFound",
    ];

    public function __construct(
        private readonly AttachmentRepository $attachmentRepository,
        private readonly LoggerInterface      $logger,
        private readonly ActionService        $actionService,
        private readonly HandlerRegistry      $handlerRegistry,
        private readonly ?CampaignContent $campaignContent = null,
    ) {
    }

    public function onSceneChange(): void
    {
        $op = $this->action->getParameters()["op"] ?? "";
        $this->logger->debug("Called SimpleShopTemplate::onSceneChange, op={$op}");

        match ($op) {
            "peruse" => $this->peruseAction(),
            "buy" => $this->buyAction(),
            default => $this->defaultAction(),
        };
    }

    public function defaultAction(): void
    {
        $this->logger->debug("Called SimpleShopTemplate::defaultAction");

        $this->addDefaultActions();
    }

    public function peruseAction(): void
    {
        $this->logger->debug("Called SimpleShopTemplate::peruseAction");

        $wealth = $this->handlerRegistry->get(WealthHandler::class);
        $equipment = $this->handlerRegistry->get(EquipmentHandler::class);

        $slot = ($this->scene->templateConfig["type"]??null) === "armor" ? EquipmentHandler::ArmorSlot : EquipmentHandler::WeaponSlot;

        try {
            $attachment = $this->attachmentRepository->getOneByAttachmentClass(SimpleShopAttachment::class);
        } catch (EntityNotFoundException $e) {
            $this->logger->critical("SimpleShopAttachment disappeared (scene: {$this->scene->id})", context: [
                "scene" => $this->scene,
                "class" => SimpleShopAttachment::class,
            ]);

            $this->stage->paragraphs = [
                new Paragraph(
                    id: self::Paragraph["peruse"],
                    text: <<<Twig
                        You are shown the wares, but the shelves are all empty. Actually, the shelves are not really empty,
                        its that the shelves themselves are ... not there. Its empty space. That is weird, you think. 
                        Maybe you should ask the gods whats wrong?
                        Twig,
                )
            ];
            return;
        }

        $this->logger->debug("Add SimpleShopAttachment to Scene (id={$attachment->id})");

        $buyAction = new Action($this->scene, parameters: ["op" => "buy", "equipmentSet" => $this->equipmentSet()]);
        $this->actionService->addHiddenAction($this->stage, $buyAction);

        $oldItem = $equipment->getItemInSlot($this->character, $slot);

        $this->stage->paragraphs = [
            new Paragraph(
                id: self::Paragraph["peruse"],
                text: $this->shopCopy("shop_text", "peruse"),
                context: [
                    "amount" => $this->getTradeInValue($oldItem?->getValue() ?? 0),
                    "item" => $oldItem?->getName() ?? "None equipped",
                ]
            )
        ];

        $inventory = $this->inventory();
        $stockActionIds = null;
        $equippedStock = [];
        if ($this->equipmentSet() !== null) {
            $stockActionIds = [];
            $group = new ActionGroup("lots.shop.discordStock", $this->scene->title);
            $tradeIn = $this->getTradeInValue($oldItem?->getValue() ?? 0);
            $minimumCost = null;
            foreach ($inventory as $index => $item) {
                if ($oldItem?->getName() === $item["name"] && $oldItem->getValue() === $item["price"]
                    && $oldItem->getStrength() === $item["strength"]) {
                    $equippedStock[$index] = true;
                    continue;
                }
                $cost = $item["price"] - $tradeIn;
                $minimumCost = $minimumCost === null ? $cost : min($minimumCost, $cost);
                if ($wealth->getGold($this->character) < $cost) {
                    continue;
                }
                $stat = $slot === EquipmentHandler::ArmorSlot ? "Defence" : "Attack";
                $priceLabel = $cost < 0 ? abs($cost) . " money back" : $cost . " money";
                $button = new Action($this->scene,
                    sprintf("%s · %s +%d · %s", $item["name"], $stat, $item["strength"], $priceLabel),
                    ["op" => "buy", "equipmentSet" => $this->equipmentSet(), SimpleShopAttachment::ActionParameterName => $index]);
                $group->addAction($button);
                $stockActionIds[$index] = $button->id;
            }
            if ($group->getActions() === []) {
                $this->stage->addParagraph(new Paragraph(
                    id: "lots.shop.unaffordable",
                    text: $minimumCost === null ? "There are no tactics for sale here."
                        : sprintf("You can’t afford another tactic here yet. The cheapest costs %d money after any trade-in.", $minimumCost),
                ));
            }
            $this->stage->addActionGroup($group);
        }

        $this->stage->addAttachment(
            $attachment, [
                "buyActionId" => $buyAction->id,
                "inventory" => $inventory,
                "tradeIn" => $this->getTradeInValue($oldItem?->getValue() ?? 0),
                "stockActionIds" => $stockActionIds,
                "equippedStock" => $equippedStock,
            ]
        );
    }

    public function buyAction(): void
    {
        $this->logger->debug("Called SimpleShopTemplate::buyAction");

        $wealth = $this->handlerRegistry->get(WealthHandler::class);
        $equipment = $this->handlerRegistry->get(EquipmentHandler::class);

        $itemId = (int)($this->action->getParameters()[SimpleShopAttachment::ActionParameterName] ?? -1);
        $inventory = $this->action->getParameter("equipmentSet") === $this->equipmentSet() ? $this->inventory() : [];
        $slot = $this->scene->templateConfig["type"] === "armor" ? EquipmentHandler::ArmorSlot : EquipmentHandler::WeaponSlot;
        $oldItem = $equipment->getItemInSlot($this->character, $slot);
        $item = $inventory[$itemId] ?? null;

        if (!isset($inventory[$itemId])) {
            $this->logger->debug("Buying item with number {$itemId}, but does not exist.");

            $paragraph = new Paragraph(
                id: "lotgd2.paragraph.shopTemplate.boughtItemNotFound",
                text: $this->scene->templateConfig["text"]["itemNotFound"] ?? "",
            );
        } else {
            $this->logger->debug("Buying item with number {$itemId}.");

            $equipmentItem = new EquipmentItem(
                name: $item["name"],
                strength: $item["strength"],
                value: $item["price"],
            );


            if ($wealth->getGold($this->character) + $this->getTradeInValue($oldItem?->getValue() ?? 0) >= $equipmentItem->getValue()) {
                $equipment->setItemInSlot($this->character, $slot, $equipmentItem);
                $wealth->addGold($this->character, -($equipmentItem->getValue() - $this->getTradeInValue($oldItem?->getValue() ?? 0)));

                $paragraph = new Paragraph(
                    id: self::Paragraph["buy"],
                    text: $this->shopCopy("purchase_text", "buy"),
                );
            } else {
                $paragraph = new Paragraph(
                    id: "lotgd2.paragraph.shopTemplate.boughtWithNotEnoughGold",
                    text: $this->scene->templateConfig["text"]["notEnoughGold"],
                );
            }
        }

        $paragraph->addContext("newItem", $item["name"] ?? "Unknown item");
        $this->stage->paragraphs = [$paragraph];

        // The campaign shops show their sales pitch only when browsing.
        if ($this->equipmentSet() === null) {
            $this->stage->addParagraph(new Paragraph(
                id: self::Paragraph["peruse"],
                text: $this->shopCopy("shop_text", "peruse"),
                context: [
                    "amount" => $this->getTradeInValue($oldItem?->getValue() ?? 0),
                    "item" => $oldItem?->getName() ?? "None equipped",
                ],
            ));
        }

        $this->addDefaultActions();
    }

    public function addDefaultActions(): void
    {
        $this->stage->addActionGroup(
            new ActionGroup(self::ActionGroupShop, $this->scene->title, -10)
        );

        $this->stage->addAction(
            self::ActionGroupShop,
            new Action($this->scene, "Browse", ["op" => "peruse"])
        );
    }

    private function shopCopy(string $field, string $configKey): string
    {
        $copy = $this->campaignContent?->liveLocationCopy($this->scene->getProperty('lots.location'));
        return $copy[$field] ?? $this->scene->templateConfig['text'][$configKey] ?? '';
    }

    private function equipmentSet(): ?int
    {
        return isset($this->scene->properties["lots.location"])
            ? $this->campaignContent->campaign($this->character)["equipment_set"]
            : null;
    }

    private function inventory(): array
    {
        if ($this->equipmentSet() === null) {
            return $this->scene->templateConfig["items"] ?? [];
        }
        return $this->campaignContent->stock($this->character,
            $this->scene->templateConfig["type"] === "armor" ? "defensive" : "offensive");
    }

    private function getTradeInValue(int $value): int
    {
        return (int)round($value * 0.75);
    }
}
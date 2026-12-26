<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Attribute\TemplateType;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\AlertParagraph;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Form\Scene\SceneTemplate\HealerTemplateType;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Scene\SceneAttachment\SimpleFormAttachment;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * @phpstan-type HealerTemplateConfiguration array{
 *      stealHealth: bool,
 *      text: array{
 *          onEntryAndHealthy: string,
 *          onEntryAndDamaged: string,
 *          onEntryAndOverhealed: string,
 *          onHealEnoughGold: string,
 *          onHealAlert: string,
 *          onHealNotEnoughGold: string,
 *      },
 *      actionGroupPotionTitle: string,
 *      actionCompleteHealingTitle: string,
 *  }
 * @implements SceneTemplateInterface<HealerTemplateConfiguration>
 */
#[Autoconfigure(public: true)]
#[TemplateType(HealerTemplateType::class)]
class HealerTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    const ActionGroupPotions = "lotgd2.actionGroup.healerTemplate.potions";
    const ActionCompleteHealing = "lotgd2.action.healerTemplate.complete";
    const ActionPartialHealing = "lotgd2.action.healerTemplate.partial";
    public const int VERSION = 2;
    public const string CUSTOM = "lots.healer.custom";

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Security        $security,
        private readonly HandlerRegistry $handlerRegistry,
        private readonly ?CampaignContent $content = null,
        private readonly ?AttachmentRepository $attachments = null,
        private readonly ?ActionService $actions = null,
    ) {

    }

    public function onSceneChange(): void
    {
        $op = $this->action->getParameter("op") ?? null;
        if ($this->scene->getProperty('lots.location') === 'healer' && $op !== 'cheat') {
            $this->stage->setProperty('lots.healerVersion', self::VERSION);
            $this->politicalHealing($op);
            return;
        }

        if ($op === "cheat") {
            $what = $this->action->getParameter("what") ?? null;

            if ($what === "heal") {
                $this->handlerRegistry->get(HealthHandler::class)->heal($this->character);
            }
        }

        match($op) {
            default => $this->defaultAction(),
            "heal" => $this->healAction(),
        };
    }

    private function politicalHealing(?string $op): void
    {
        $health = $this->handlerRegistry->get(HealthHandler::class);
        $wealth = $this->handlerRegistry->get(WealthHandler::class);
        $missing = max(0, $health->getMaxHealth($this->character) - $health->getHealth($this->character));
        $gold = max(0, $wealth->getGold($this->character));

        if (!$health->isAlive($this->character)) {
            $this->stage->paragraphs = [new Paragraph('lots.healer.exile', 'You are in political exile. Make a comeback to restore your credibility.')];
            return;
        }
        if ($missing === 0) {
            $this->stage->paragraphs = [new Paragraph('lots.healer.healthy',
                'Annalise glances at her calendar. “Good news. You don’t have a crisis. My next client does.”')];
            return;
        }

        $fullPrice = $this->getPrice($this->character);
        $affordable = self::affordableAmount($missing, $fullPrice, $gold);
        $data = $this->action->getParameter(SimpleFormAttachment::ActionParameterName, []);
        $custom = $op === 'heal-custom' && array_key_exists('amount', is_array($data) ? $data : []);
        if ($op === 'heal-all' || $op === 'heal-affordable' || $op === 'heal-amount' || $custom || $op === 'heal') {
            $raw = match ($op) {
                'heal-all' => $missing,
                'heal-affordable' => $affordable,
                'heal' => $this->action->getParameter('amount'), // An already-rendered legacy action.
                default => is_array($data) ? ($data['amount'] ?? null) : null,
            };
            $this->stage->clearParagraphs();
            $amount = is_int($raw) || (is_string($raw) && preg_match('/^[0-9]{1,9}$/D', $raw)) ? (int) $raw : 0;
            if ($amount <= 0 || $amount > $missing) {
                $this->stage->addParagraph(new Paragraph('lots.healer.invalid', $op === 'heal-affordable'
                    ? 'You can’t afford to restore any credibility right now.'
                    : "Choose a whole amount between 1 and {$missing}."));
            } else {
                $price = self::amountPrice($amount, $missing, $fullPrice);
                if ($price > $gold) {
                    $this->stage->addParagraph(new Paragraph('lots.healer.insufficient', "You need {$price} money for that option."));
                } else {
                    $health->heal($this->character, $amount);
                    $wealth->addGold($this->character, -$price);
                    $this->stage->addParagraph(new Paragraph('lots.healer.recovered',
                        $this->content?->liveLocationCopy('healer')['heal_text'] ?? 'Annalise helps you work out what to say next.'));
                    $this->stage->addParagraph(new AlertParagraph(id: 'lots.healer.result',
                        text: "Credibility recovered: {$amount}. You paid {$price} money.", color: 'light-red'));
                }
            }
            $missing = max(0, $health->getMaxHealth($this->character) - $health->getHealth($this->character));
            if ($missing === 0) {
                return;
            }
            $fullPrice = $this->getPrice($this->character);
            $gold = max(0, $wealth->getGold($this->character));
            $affordable = self::affordableAmount($missing, $fullPrice, $gold);
        }

        if ($op === 'heal-custom' && !$custom) {
            $this->stage->clearParagraphs();
            $attachment = $this->attachments?->findOneByAttachmentClass(SimpleFormAttachment::class);
            if ($attachment !== null && $this->actions !== null) {
                $formAction = new Action($this->scene, parameters: ['op' => 'heal-amount']);
                $this->actions->addHiddenAction($this->stage, $formAction);
                $this->stage->addAttachment($attachment, [
                    'actionId' => $formAction->id, 'healingAmount' => true,
                    'form' => [['amount', TextType::class, [
                        'label' => 'Credibility to restore', 'required' => true, 'trim' => false,
                        'attr' => ['inputmode' => 'numeric', 'pattern' => '[0-9]*', 'maxlength' => 9],
                        'help' => "Missing: {$missing}. You can afford up to {$affordable}.",
                    ]]],
                ]);
                $this->stage->addParagraph(new Paragraph('lots.healer.custom', 'How much credibility would you like to restore?'));
            } else {
                $this->stage->addParagraph(new Paragraph('lots.healer.formUnavailable', 'Custom recovery is unavailable right now.'));
            }
        } else {
            $this->stage->addParagraph(new Paragraph('lots.healer.quote', "Restore all {$missing} missing credibility for {$fullPrice} money."));
        }

        $group = new ActionGroup(self::ActionGroupPotions, 'Credibility');
        $group->addAction(new Action($this->scene, "Restore all ({$fullPrice} money)", ['op' => 'heal-all'], reference: self::ActionCompleteHealing));
        if ($affordable < $missing) {
            $affordablePrice = self::amountPrice($affordable, $missing, $fullPrice);
            $group->addAction(new Action($this->scene, "As much as I can afford ({$affordable} for {$affordablePrice} money)", ['op' => 'heal-affordable']));
        }
        $group->addAction(new Action($this->scene, 'Custom amount', ['op' => 'heal-custom'], reference: self::CUSTOM));
        $this->stage->addActionGroup($group);
    }

    private static function amountPrice(int $amount, int $missing, int $fullPrice): int
    {
        if ($missing <= 0 || $amount <= 0 || $fullPrice <= 0) return 0;
        // Use exact integer arithmetic in the normal range so rounding cannot add a gold.
        if ($amount <= intdiv(PHP_INT_MAX - $missing + 1, $fullPrice)) {
            return intdiv($fullPrice * $amount + $missing - 1, $missing);
        }
        return (int) ceil($fullPrice * ($amount / $missing));
    }

    private static function affordableAmount(int $missing, int $fullPrice, int $gold): int
    {
        if ($fullPrice <= $gold) return $missing;
        $lo = 0;
        $hi = $missing;
        // Find the largest affordable exact amount at the same quoted proportional rate.
        while ($lo < $hi) {
            $mid = $lo + intdiv($hi - $lo + 1, 2);
            if (self::amountPrice($mid, $missing, $fullPrice) <= $gold) $lo = $mid;
            else $hi = $mid - 1;
        }
        return $lo;
    }

    public function defaultAction(): void
    {
        $this->logger->debug("Called HealerTemplate::defaultAction");
        $healthHandler = $this->handlerRegistry->get(HealthHandler::class);

        if ($healthHandler->isAlive($this->character) === false) {
            $this->stage->paragraphs = [
                new Paragraph(
                    "lotgd2.paragraph.healerTemplate.isDeadMessage",
                    "You are dead and cannot get healing from the Healer's hut. Try waiting for a new day to continue playing."
                ),
            ];
        } elseif ($healthHandler->getHealth($this->character) < $healthHandler->getMaxHealth($this->character)) {
            $this->stage->addParagraph(new Paragraph(
                id: "lotgd2.paragraph.healerTemplate.onEntryAndDamaged",
                text: $this->scene->templateConfig["text"]["onEntryAndDamaged"],
                context: ["price" => $this->getPrice($this->character)],
            ));

            $this->addPotionActions();
        } elseif ($healthHandler->getHealth($this->character) > $healthHandler->getMaxHealth($this->character) && ($this->scene->templateConfig["stealHealth"] ?? true) === true) {
            $this->stage->addParagraph(new Paragraph(
                id: "lotgd2.paragraph.healerTemplate.onEntryAndOverhealed",
                text: $this->scene->templateConfig["text"]["onEntryAndOverhealed"],
            ));
        } else {
            $this->stage->addParagraph(new Paragraph(
                id: "lotgd2.paragraph.healerTemplate.onEntryAndHealthy",
                text: $this->scene->templateConfig["text"]["onEntryAndHealthy"],
            ));
        }

        if ($this->security->isGranted("ROLE_CHEATS_ENABLED")) {
            $cheatsGroup = new ActionGroup("lotgd2.actionGroup.healerTemplate.cheats", "Cheats");
            $cheatsGroup->setActions([
                new Action(
                    scene: $this->scene,
                    title: "#! Complete Heal",
                    parameters: ["op" => "cheat", "what" => "heal"],
                    reference: "lotgd2.action.healerTemplate.cheats.experience",
                ),
            ]);
            $this->stage->addActionGroup($cheatsGroup);
        }
    }

    public function healAction(): void
    {
        $this->logger->debug("Called HealerTemplate::defaultAction");

        $healthHandler = $this->handlerRegistry->get(HealthHandler::class);
        $wealthHandler = $this->handlerRegistry->get(WealthHandler::class);

        $amount = (int)($this->action->getParameter("amount") ?? 0);
        $price = (int)($this->action->getParameter("price") ?? 0);

        if ($price === 0 or $wealthHandler->getGold($this->character) >= $price) {
            $this->logger->debug("{$this->character->id}: Healed by $amount for $price gold.");

            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.healerTemplate.onHealEnoughGold",
                    text: $this->content?->liveLocationCopy($this->scene->getProperty("lots.location"))["heal_text"]
                        ?? $this->scene->templateConfig["text"]["onHealEnoughGold"] ?? "",
                    context: [
                        "price" => $price,
                        "amount" => $amount,
                    ],
                ),
                new AlertParagraph(
                    id: "lotgd2.paragraph.healerTemplate.onHealAlert",
                    text: $this->scene->templateConfig["text"]["onHealAlert"] ?? "",
                    context: [
                        "price" => $price,
                        "amount" => $amount,
                    ],
                    color: 'light-red',
                )
            ];

            $healthHandler->heal($this->character, $amount);
            $wealthHandler->addGold($this->character, -$price);
        } else {
            $this->stage->paragraphs = [
                new Paragraph(
                    id: "lotgd2.paragraph.healerTemplate.onHealNotEnoughGold",
                    text: $this->scene->templateConfig["text"]["onHealNotEnoughGold"] ?? "",
                    context: [
                        "price" => $price,
                    ],
                )
            ];
        }
    }

    public function getPrice(Character $character): int
    {
        $healthHandler = $this->handlerRegistry->get(HealthHandler::class);
        $level = max(1, $character->level);
        $price = log($level) * ($healthHandler->getMaxHealth($character) - $healthHandler->getHealth($character) + 10);

        return (int)round($price);
    }

    public function addPotionActions(): void
    {
        $healthHandler = $this->handlerRegistry->get(HealthHandler::class);
        $actionGroup = new ActionGroup(
            id: self::ActionGroupPotions,
            title: $this->scene->templateConfig["actionGroupPotionTitle"] ?? "",
        );

        $healthDelta = $healthHandler->getMaxHealth($this->character) - $healthHandler->getHealth($this->character);
        $price = $this->getPrice($this->stage->owner);

        $actionGroup->addAction(new Action(
            scene: $this->scene,
            title: $this->scene->templateConfig["actionCompleteHealingTitle"] ?? "",
            parameters: ["op" => "heal", "amount" => $healthDelta, "price" => $price],
            reference: self::ActionCompleteHealing,
        ));

        $healOptionList = [$healthDelta => $price];

        // Only add partial healing options if healing is not free
        // Healing is usually free on level 1
        if ($price > 0) {
            for ($i = 90; $i > 0; $i -= 10) {
                $partialPrice = (int)ceil($price * $i / 100);
                $partialHeal = (int)round(max(1, $healthDelta * $i / 100));

                if (isset($healOptionList[$partialHeal])) {
                    continue;
                }

                $actionGroup->addAction(new Action(
                    scene: $this->scene,
                    title: "Recover {$partialHeal} credibility for {$partialPrice} money",
                    parameters: ["op" => "heal", "amount" => $partialHeal, "price" => $partialPrice],
                    reference: self::ActionPartialHealing . ".$i",
                ));

                $healOptionList[$partialHeal] = $partialPrice;
            }
        }

        $this->stage->addActionGroup($actionGroup);
    }
}
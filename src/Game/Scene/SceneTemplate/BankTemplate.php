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
use LotGD2\Event\StageChangeEvent;
use LotGD2\Form\Scene\SceneTemplate\BankTemplateType;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneAttachment\SimpleFormAttachment;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use LotGD2\Repository\SceneRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * @phpstan-type BankTemplateConfiguration array{
 *     tellerName: string,
 *     accountName: string,
 *     minInterest: int,
 *     maxInterest: int,
 *     maxGoldInBank: int,
 *     turnsLeftBeforeInterest: int,
 *     text: array{
 *         deposit: string,
 *         withdraw: string,
 *     }
 * }
 * @implements SceneTemplateInterface<BankTemplateConfiguration>
 */
#[Autoconfigure(public: true)]
#[TemplateType(BankTemplateType::class)]
class BankTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    const string DefaultBankAccountName = "defaults";

    public function __construct(
        private readonly LoggerInterface      $logger,
        private readonly Stopwatch            $stopwatch,
        private readonly AttachmentRepository $attachmentRepository,
        private readonly SceneRepository      $sceneRepository,
        private readonly DiceBagInterface     $diceBag,
        private readonly ActionService        $actionService,
        private readonly HandlerRegistry      $handlerRegistry,
    ) {
    }

    public function onSceneChange(): void
    {
        $op = $this->action->getParameter("op", "");
        $this->logger->debug("Called BankTemplate::onSceneChange, op={$op}");

        $sceneText = $this->stage->paragraphs[Stage::SceneText] ?? null;
        $sceneText?->addContext("tellerName", $this->scene->templateConfig["tellerName"]);
        $sceneText?->addContext("goldInBank", $this->getGoldInBank($this->stage->owner, $this->scene->templateConfig));

        match ($op) {
            "depositOrWithdraw", "bankTransfer", "depositAll", "withdrawAll" => $this->depositOrWithdrawAction(),
            default => $this->defaultAction(),
        };
    }

    public function depositOrWithdrawAction(): void
    {
        $this->logger->debug("Called BankTemplate::depositOrWithdrawAction");

        $character = $this->stage->owner;
        $actionData = $this->action->getParameters()[SimpleFormAttachment::ActionParameterName] ?? [];
        $op = $this->action->getParameter("op");
        if ($op === "withdrawAll") {
            $actionData = ["withdraw" => true];
        }
        if ($op === "bankTransfer") {
            // Only the new form's explicit direction is allowed; an empty amount
            // means all, but 0, negative and malformed amounts are not requests for all.
            $direction = $actionData["direction"] ?? null;
            $requested = $actionData["amount"] ?? null;
            if (!in_array($direction, ["deposit", "withdraw"], true)
                || ($requested !== null && (!is_int($requested) || $requested <= 0))) {
                $this->stage->addParagraph(new Paragraph(id: "lots.bank.invalid",
                    text: "Choose Deposit or Withdraw, and enter a positive whole amount or leave it blank for all."));
                $this->defaultAction();
                return;
            }
            $actionData["withdraw"] = $direction === "withdraw";
        }
        $amount = (int)abs($actionData["amount"] ?? 0);

        if (isset($actionData["withdraw"]) and $actionData["withdraw"] === true) {
            if ($amount === 0) {
                // If amount is 0, we withdraw everything
                $amount = $this->getGoldInBank($character, $this->scene->templateConfig);
            }

            $amount = max(0, min($amount, $this->getGoldInBank($character, $this->scene->templateConfig)));

            $this->addGoldInBank($character, $this->scene->templateConfig, -$amount);
            $this->handlerRegistry->get(WealthHandler::class)->addGold($character, $amount);

            $accountName = $this->scene->templateConfig['accountName'] ?? self::DefaultBankAccountName;
            $this->logger->debug("Withdrew {$amount} gold from the bank (bank account name: {$accountName})");

            $paragraph = new Paragraph(
                id: "lotgd2.paragraph.bankTemplate.withdraw",
                text: $this->scene->templateConfig["text"]["withdraw"],
            );
        } else {
            if ($amount === 0) {
                // If amount is 0, we deposit everything
                $amount = $this->handlerRegistry->get(WealthHandler::class)->getGold($character);
            }

            $amount = min($amount, $this->handlerRegistry->get(WealthHandler::class)->getGold($character));

            $this->addGoldInBank($character, $this->scene->templateConfig, $amount);
            $this->handlerRegistry->get(WealthHandler::class)->addGold($character, -$amount);

            $accountName = $this->scene->templateConfig['accountName'] ?? self::DefaultBankAccountName;
            $this->logger->debug("Deposited {$amount} gold to the bank (bank account name: {$accountName})");

            $paragraph = new Paragraph(
                id: "lotgd2.paragraph.bankTemplate.deposit",
                text: $this->scene->templateConfig["text"]["deposit"],
            );
        }

        $paragraph->context = [
            "amount" => $amount,
            "goldInBank" => $this->getGoldInBank($character, $this->scene->templateConfig),
            "goldInHand" => $this->handlerRegistry->get(WealthHandler::class)->getGold($character),
        ];

        $this->stage->paragraphs = [$paragraph];
        $this->defaultAction();
    }

    public function defaultAction(): void
    {
        $this->logger->debug("Called BankTemplate::defaultAction");

        $attachment = $this->attachmentRepository->findOneByAttachmentClass(SimpleFormAttachment::class);
        if (isset($this->scene->properties["lots.location"])) {
            $this->stage->addParagraph(new Paragraph(id: "lots.bank.balance", text: "Account balance: {{ balance }}.",
                context: ["balance" => $this->getGoldInBank($this->character, $this->scene->templateConfig)]));
            // Discord cannot render the amount form. Keep its all-balance actions;
            // show them on web only as a fallback if the form attachment is missing.
            $groupId = ActionGroup::EMPTY;
            if ($attachment) {
                $groupId = "lots.bank.discordTransfer";
                $this->stage->addActionGroup(new ActionGroup($groupId, "Bank"));
            }
            $this->stage->addAction($groupId, new Action($this->scene, "Deposit all", ["op" => "depositAll"]));
            $this->stage->addAction($groupId, new Action($this->scene, "Withdraw all", ["op" => "withdrawAll"]));
        }

        if ($attachment) {
            $formAction = new Action($this->scene, parameters: ["op" => "bankTransfer"]);
            $this->actionService->addHiddenAction($this->stage, $formAction);

            $this->stage->addAttachment($attachment, [
                "actionId" => $formAction->id,
                "bankTransfer" => true,
                "form" => [
                    ["amount", TextType::class, [
                        "label" => "Amount", "required" => false, "trim" => false,
                        "attr" => ["inputmode" => "numeric", "pattern" => "[0-9]*", "placeholder" => "All"],
                        "help" => "Leave blank to transfer all.",
                    ]],
                ],
            ]);

            $this->logger->debug("Add SimpleFormAttachment (id={$attachment->id})");
        } else {
            $this->logger->critical("Cannot attach attachment " . SimpleFormAttachment::class . ": Not installed.");
        }
    }

    /**
     * @param Character $character
     * @param BankTemplateConfiguration $templateConfig
     * @return int
     */
    public function getGoldInBank(Character $character, array $templateConfig): int
    {
        $bankProperties = $character->getProperty("bank", []);
        $accountName = $templateConfig["accountName"] ?? self::DefaultBankAccountName;
        if (empty($bankProperties)) {
            return 0;
        } elseif (isset($bankProperties[$accountName])) {
            return $bankProperties[$accountName];
        } else {
            return 0;
        }
    }

    /**
     * @param Character $character
     * @param BankTemplateConfiguration $templateConfig
     * @param int $amount
     * @return void
     */
    public function setGoldInBank(Character $character, array $templateConfig, int $amount): void
    {
        $bankProperties = $character->getProperty("bank", []);
        $bankProperties[$templateConfig["accountName"] ?? self::DefaultBankAccountName] = $amount;
        $character->setProperty("bank", $bankProperties);
    }

    /**
     * @param Character $character
     * @param BankTemplateConfiguration $templateConfig
     * @param int $amount
     * @return void
     */
    public function addGoldInBank(Character $character, array $templateConfig, int $amount): void
    {
        $this->setGoldInBank($character, $templateConfig, $this->getGoldInBank($character, $templateConfig) + $amount);
    }

    #[AsEventListener(event: NewDay::OnNewDayAfter)]
    public function onNewDayEvent(StageChangeEvent $event): void
    {
        $this->stopwatch->start("lotgd2.BankTemplate.onNewDayEvent");
        $defaultConfig = new BankTemplateType()->getDefaultData();

        $scenes = $this->sceneRepository->findBy(["templateClass" => self::class], ["id" => "ASC"]);
        $bankAccounts = [];

        foreach ($scenes as $scene) {
            /** @var BankTemplateConfiguration $config */
            $config = $scene->templateConfig;

            $bankAccount = $config["accountName"] ?? self::DefaultBankAccountName;

            if (isset($bankAccounts[$bankAccount])) {
                continue;
            }

            $bankAccounts[$bankAccount] = true;

            $i = $scene->id;

            $minInterest = $config["minInterest"] ?? $defaultConfig["minInterest"] ?? 0;
            $maxInterest = $config["maxInterest"] ?? $defaultConfig["maxInterest"] ?? 0;
            $maxGoldInBank = $config["maxGoldInBank"] ?? 10_000;
            $turnsLeftBeforeInterest = $config["turnsLeftBeforeInterest"] ?? 4;

            $interestRate = $this->diceBag->pseudoBell((int)round($minInterest), (int)round($maxInterest)) / 100;
            $goldInBank = $this->getGoldInBank($event->character, $config);
            $interest = (int)round($interestRate * $goldInBank);

            $text = null;
            $color = "light-yellow";

            if ($goldInBank < 0) {
                // Character has dept
                if ($goldInBank < -$maxGoldInBank) {
                    // Character owes a dept larger than the limit; let's not bankrupt him further.
                    $interest = 0;
                    $text = "The bank <l:highlight>{{ bankName }}</l:highlight> forgoes their right to collect interest on your dept. <l:highlight>You owe enough money already.</l:highlight>";
                    $color = "light-orange";
                } else {
                    $text = "The bank <l:highlight>{{ bankName }}</l:highlight>'s interest rate today is <l:highlight>{{ bankInterestRate }}%</l:highlight>. <l:highlight>Your dept increases by an additional {{ bankInterest|abs }} gold</l:highlight>.";
                    $color = "light-red";
                }
            } elseif ($goldInBank > 0) {
                // Character has money
                if ($goldInBank > $maxGoldInBank) {
                    // Character has more gold than the maximum; the bank does not pay out interest.
                    $interest = 0;
                    $text = "The bank <l:highlight>{{ bankName }}</l:highlight> does not pay out your interest to retain solvency. <l:highlight>You have already enough savings.</l:highlight>";
                    $color = "light-orange";
                } elseif ($turnsLeftBeforeInterest >= 0 && $turnsLeftBeforeInterest <= $this->handlerRegistry->get(HealthHandler::class)->getTurns($event->characterBefore)) {
                    $interest = 0;
                    $text = "The bank <l:highlight>{{ bankName }}</l:highlight>'s interest rate today is <l:highlight>{{ bankInterestRate }}%</l:highlight>, but you will not earn interest. <l:highlight>This bank only gives interest to those who work.</l:highlight>";
                    $color = "light-orange";
                } else {
                    $text = "The bank <l:highlight>{{ bankName }}</l:highlight>'s interest rate today is <l:highlight>{{ bankInterestRate }}%</l:highlight>. You earned <l:highlight>{{ bankInterest|abs }} gold interest</l:highlight>.";
                }
            }

            $context = [
                "bankName" => $scene->title,
                "bankInterestRate" => $interestRate*100,
                "bankInterest" => $interest,
            ];

            if ($text) {
                $event->stage->addParagraph(new AlertParagraph(
                    id: "lotgd2.paragraph.BankTemplate.onNewDay",
                    text: $text,
                    context: $context,
                    color: $color,
                ));
            }

            $this->addGoldInBank($event->character, $config, $interest);
        }

        $this->stopwatch->stop("lotgd2.BankTemplate.onNewDayEvent");
    }
}
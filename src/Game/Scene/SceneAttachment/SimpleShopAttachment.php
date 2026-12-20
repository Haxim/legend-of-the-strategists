<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneAttachment;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Security\CharacterAccess;
use LotGD2\Game\Stage\ActionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent(
    name: 'Attachment::SimpleShopAttachment',
    template: "component/Scene/SceneAttachment/SimpleShopAttachment.html.twig",
)]
final class SimpleShopAttachment implements SceneAttachmentInterface
{
    use DefaultActionTrait;
    use ComponentToolsTrait;
    use DefaultAttachmentTrait;

    public ?string $purchaseNotice = null;

    const string ActionParameterName = "SimpleShopAttachment::ItemId";

    #[LiveAction]
    public function buyItem(
        CharacterAccess $access,
        LoggerInterface $logger,
        EntityManagerInterface $entityManager,
        ActionService $actionService,
        #[LiveArg]
        int $itemNumber,
    ): void {
        $access->requireStageOwnership($this->character, $this->stage->owner);
        $this->checkAttachment();
        $this->purchaseNotice = null;

        // The campaign uses one immutable, server-generated action per stock item on both clients.
        if (is_array($this->config["stockActionIds"] ?? null)) {
            $actionId = $this->config["stockActionIds"][$itemNumber] ?? null;
            $action = is_string($actionId) ? $actionService->getActionById($this->stage, $actionId) : null;
            if ($action === null || $action->getParameter(self::ActionParameterName) !== $itemNumber) {
                $logger->notice('Shop purchase no longer matches the current stock.', [
                    'reason' => !is_string($actionId) ? 'not-in-offered-stock'
                        : ($action === null ? 'action-no-longer-present' : 'item-number-mismatch'),
                ]);
                $this->purchaseNotice = 'That tactic is no longer available at this price. Leave the shop and browse again.';
                return;
            }
            $this->emit("takeAction", ["actionId" => $actionId]);
            return;
        }

        $actionId = (string)($this->config["buyActionId"] ?? "");
        $action = $actionService->getActionById($this->stage, $actionId);

        if (!$action) {
            $logger->critical("Unknown action id in SimpleShopAttachment::buyItem() for character {$this->character->id}");
            throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Modify action
        $action->setParameter(self::ActionParameterName, $itemNumber);
        $entityManager->persist($this->stage);
        $entityManager->flush();

        $this->emit("takeAction", ["actionId" => $actionId]);
    }
}
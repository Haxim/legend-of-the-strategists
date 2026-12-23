<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneAttachment;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Security\CharacterAccess;
use LotGD2\Game\Stage\ActionService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent(
    name: 'Attachment::SimpleFormAttachment',
    template: "component/Scene/SceneAttachment/SimpleFormAttachment.html.twig",
)]
final class SimpleFormAttachment extends AbstractController implements SceneAttachmentInterface
{
    use DefaultActionTrait;
    use DefaultAttachmentTrait;
    use ComponentWithFormTrait;
    use ComponentToolsTrait;

    const string ActionParameterName = "SimpleFormAttachment::FormData";

    /**
     * @var array<string, mixed>
     */
    #[LiveProp]
    public ?array $initialFormData = null;

    public function __construct(
    ) {
    }

    #[LiveAction]
    public function save(
        CharacterAccess $access,
        ActionService $actionService,
        LoggerInterface $logger,
        EntityManagerInterface $entityManager,
        #[LiveArg] ?string $direction = null,
    ): void {
        $access->requireStageOwnership($this->character, $this->stage->owner);
        if (($this->config["bankTransfer"] ?? false) && !in_array($direction, ["deposit", "withdraw"], true)) {
            // An implicit form submission (e.g. Return) must not transfer money.
            return;
        }
        $this->submitForm();

        $actionId = (string)($this->config["actionId"] ?? "");
        $action = $actionService->getActionById($this->stage, $actionId);

        if (!$action) {
            $logger->critical("Unknown action id in SimpleFormAttachment::buyItem() for character {$this->character->id}");
            throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Modify action
        $data = $this->getForm()->getData();
        if ($action->getParameter("op") === "bankTransfer") {
            $data["direction"] = $direction;
            $amount = $data["amount"] ?? null;
            $data["amount"] = $amount === null || $amount === "" ? null : (int) $amount;
        }
        $action->setParameter(self::ActionParameterName, $data);
        $entityManager->persist($this->stage);
        $entityManager->flush();

        $this->emit("takeAction", ["actionId" => $actionId]);
    }

    private function getDataModelValue(): ?string
    {
        // Keep the current amount synchronized without rerendering on blur
        // just as the user taps a transfer button.
        return (($this->config["bankTransfer"] ?? false) || ($this->config["healingAmount"] ?? false)) ? "norender|*" : "on(change)|*";
    }

    /**
     * @return FormInterface<array<string, mixed>>
     */
    protected function instantiateForm(): FormInterface
    {
        $form = $this->createFormBuilder();
        foreach ($this->config["form"] as [$name, $type, $config]) {
            if (($this->config["bankTransfer"] ?? false) && $name === "amount") {
                // A text field with numeric input mode preserves invalid input
                // instead of a browser number field silently reading it as blank.
                $config["constraints"] = [
                    new Regex(pattern: '/^[0-9]*[1-9][0-9]*$/D', message: "Enter a positive whole amount, or leave it blank for all."),
                    new Length(max: 18, maxMessage: "Enter a smaller amount."),
                ];
            }
            if (($this->config["healingAmount"] ?? false) && $name === "amount") {
                $config["constraints"] = [
                    new NotBlank(message: "Enter a positive whole amount."),
                    new Regex(pattern: '/^[0-9]*[1-9][0-9]*$/D', message: "Enter a positive whole amount."),
                    new Length(max: 9, maxMessage: "Enter a smaller amount."),
                ];
            }
            $form->add($name, $type, $config);
        }

        return $form->getForm();
    }
}
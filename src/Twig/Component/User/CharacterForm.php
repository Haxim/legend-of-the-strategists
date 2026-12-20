<?php
declare(strict_types=1);

namespace LotGD2\Twig\Component\User;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Form\CharacterType;
use LotGD2\Game\Character\CharacterService;
use LotGD2\Game\Character\ReservedCharacterNameException;
use LotGD2\Security\CharacterAccess;
use LotGD2\Twig\Component\ComponentWithSaveStatusTrait;
use LotGD2\Twig\Component\ModalFormInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\LiveCollectionTrait;

#[AsLiveComponent(template: "component/Form/ModalForm.html.twig")]
class CharacterForm extends AbstractController implements ModalFormInterface
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;
    use LiveCollectionTrait;
    use ComponentToolsTrait;
    use ComponentWithSaveStatusTrait {
        ComponentWithSaveStatusTrait::__invoke insteadof DefaultActionTrait;
    }

    public function __construct(private readonly CharacterAccess $access)
    {
    }

    #[LiveProp]
    public ?string $key;

    #[LiveProp(fieldName: "somethingElse")]
    public ?Character $entity = null;

    #[LiveProp]
    public bool $new = true;

    public string $entityName {
        get => "character";
    }

    #[LiveAction]
    public function save(
        EntityManagerInterface $entityManager,
        CharacterService $characterService,
    ): ?Response {
        $this->access->account();
        if ($this->entity !== null) {
            $this->access->requireOwnership($this->entity);
        }
        $this->submitForm();

        /** @var Character $character */
        $character = $this->getForm()->getData();

        if ($character->id === null) {
            $nameUnavailable = 'That name is already taken. Try a different one.';
            if ($entityManager->getRepository(Character::class)->findOneBy(['name' => $character->name]) !== null) {
                $this->getForm()->get('name')->addError(new FormError($nameUnavailable));
                $this->formView = null; // Rebuild the view with this field error, keeping the submitted name.
                throw new UnprocessableEntityHttpException('Form validation failed in component.');
            }
            try {
                $characterService->saveNewCharacter($character, $entityManager);
            } catch (ReservedCharacterNameException $exception) {
                $this->getForm()->get('name')->addError(new FormError($exception->getMessage()));
                $this->formView = null;
                throw new UnprocessableEntityHttpException('Form validation failed in component.', $exception);
            } catch (UniqueConstraintViolationException) {
                // A different player may have claimed the name after the precheck.
                $this->addFlash('error', $nameUnavailable);
            }
            return $this->redirectToRoute('lotgd_main', status: Response::HTTP_SEE_OTHER);
        }

        $this->access->requireOwnership($character);
        $entityManager->flush();
        $this->emitUp("characterAdded", ["character" => $character->id]);
        $this->saved = true;
        return null;
    }

    /**
     * @return FormInterface<Character>
     */
    protected function instantiateForm(): FormInterface
    {
        $this->access->account();
        if ($this->entity !== null) {
            $this->access->requireOwnership($this->entity);
        }
        return $this->createForm(CharacterType::class, $this->entity, options: [
            "new" => $this->new,
        ]);
    }
}

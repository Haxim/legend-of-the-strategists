<?php
declare(strict_types=1);

namespace LotGD2\Controller;

use LotGD2\Game\Character\CharacterService;
use LotGD2\Game\Character\CharacterTitleService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class UcpController extends AbstractController
{
    #[Route("/ucp/characters/list", name: "lotgd_ucp_list_characters")]
    #[IsGranted("ROLE_USER")]
    public function listCharacters(
        CharacterService $characterService,
        CharacterTitleService $titles,
    ): Response {
        $characters = $characterService->getAllCharacters();
        $careerTitles = [];
        foreach ($characters as $character) {
            $careerTitles[$character->id] = $titles->getCareerTitle($character);
        }

        return $this->render("ucp/list_characters.html.twig", [
            "characters" => $characters,
            "careerTitles" => $careerTitles,
        ]);
    }
}
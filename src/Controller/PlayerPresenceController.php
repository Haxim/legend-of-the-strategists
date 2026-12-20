<?php
declare(strict_types=1);

namespace LotGD2\Controller;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\GameLoop;
use LotGD2\Security\CharacterAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PlayerPresenceController extends AbstractController
{
    #[Route('/game/{character}/who', 'lots_player_presence', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function list(Character $character, CharacterAccess $access, PlayerPresence $presence, GameLoop $game): Response
    {
        $access->requireOwnership($character);
        $game->getStage($character);

        return $this->render('game/presence.html.twig', [
            'character' => $character, 'players' => $presence->list(),
        ]);
    }
}

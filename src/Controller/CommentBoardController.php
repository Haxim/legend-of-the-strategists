<?php
declare(strict_types=1);

namespace LotGD2\Controller;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Commentary\CommentBoard;
use LotGD2\Security\CharacterAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class CommentBoardController extends AbstractController
{
    #[Route('/game/{character}/board/{location}', 'lots_comment_board', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function board(Character $character, string $location, Request $request, CharacterAccess $access, CommentBoard $board): Response
    {
        $access->requireOwnership($character);
        $route = ['character' => $character->id, 'location' => $location];
        if ($board->location($character->stage) !== $location) {
            return $this->redirectToRoute('lotgd_game_stage', ['character' => $character->id]);
        }

        $csrf = 'lots-board-' . $character->id . '-' . $location;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $error = $board->post($character, $location, $request->request->getString('comment'));
            if ($error !== null) {
                $this->addFlash('lots-board-error', $error);
            }
            return $this->redirectToRoute('lots_comment_board', $route, Response::HTTP_SEE_OTHER);
        }

        return $this->render('game/board.html.twig', [
            'character' => $character,
            'location' => $location,
            'heading' => CommentBoard::LOCATIONS[$location],
            'csrf' => $csrf,
            'posts' => $board->recent($location),
        ]);
    }
}

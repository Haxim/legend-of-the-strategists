<?php
declare(strict_types=1);

namespace LotGD2\Controller;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Presence\CampaignStandings;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\GameLoop;
use LotGD2\Security\CharacterAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class PlayerPresenceController extends AbstractController
{
    #[Route('/game/{character}/who', 'lots_player_presence', methods: ['GET'])]
    public function list(Character $character, Request $request, CharacterAccess $access, CampaignStandings $standings, GameLoop $game): Response
    {
        $access->requireOwnership($character);
        if (!PlayerPresence::availableAt($game->getStage($character))) {
            return $this->redirectToRoute('lotgd_game_stage', ['character' => $character->id]);
        }
        $result = $standings->page($character, $request->query->getString('view', 'all'),
            $request->query->getString('q'), $request->query->getInt('page', 1));
        return $this->privateResponse($this->render('game/presence.html.twig', ['character' => $character, ...$result]));
    }

    #[Route('/game/{character}/who/{target<\d+>}', 'lots_player_profile', methods: ['GET', 'POST'])]
    public function profile(Character $character, int $target, Request $request, CharacterAccess $access,
        CampaignStandings $standings, GameLoop $game, EntityManagerInterface $em): Response
    {
        $access->requireOwnership($character);
        if (!PlayerPresence::availableAt($game->getStage($character))) {
            return $this->redirectToRoute('lotgd_game_stage', ['character' => $character->id]);
        }
        $profile = $standings->profile($character, $target);
        if ($profile === null) {
            throw $this->createNotFoundException();
        }
        $csrf = 'lots-profile-' . $character->id;
        $error = null;
        if ($request->isMethod('POST')) {
            if ($target !== $character->id || !$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $bio = trim($request->request->getString('bio'));
            if (!mb_check_encoding($bio, 'UTF-8') || mb_strlen($bio) > CampaignStandings::BiographyLimit
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bio)) {
                $error = 'Keep your public bio to 400 characters or fewer.';
            } else {
                $em->getConnection()->transactional(function () use ($em, $character, $access, $bio): void {
                    $em->refresh($character, LockMode::PESSIMISTIC_WRITE);
                    $access->requireOwnership($character);
                    $character->setProperty(CampaignStandings::BiographyProperty, $bio);
                    $em->flush();
                });
                return $this->redirectToRoute('lots_player_profile', ['character' => $character->id, 'target' => $target], Response::HTTP_SEE_OTHER);
            }
        }
        return $this->privateResponse($this->render('game/player_profile.html.twig', [
            'character' => $character, 'profile' => $profile, 'csrf' => $csrf, 'error' => $error,
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)));
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}

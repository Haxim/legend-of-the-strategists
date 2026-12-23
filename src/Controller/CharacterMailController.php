<?php
declare(strict_types=1);
namespace LotGD2\Controller;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Security\CharacterAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class CharacterMailController extends AbstractController
{
    #[Route('/game/{character}/mail', 'lots_character_mail', methods: ['GET', 'POST'])]
    public function inbox(Character $character, Request $request, CharacterAccess $access, CharacterMail $mail): Response
    {
        $access->requireOwnership($character);
        $csrf = 'lots-mail-send-' . $character->id;
        $draft = ['recipient' => $request->isMethod('GET') ? mb_substr($request->query->getString('to'), 0, 50) : '', 'subject' => '', 'body' => ''];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            foreach (array_keys($draft) as $field) {
                $draft[$field] = $request->request->getString($field);
            }
            $error = $mail->send($character, $draft['recipient'], $draft['subject'], $draft['body']);
            if ($error === null) {
                $this->addFlash('lots-mail-status', 'Note sent.');
                return $this->redirectToRoute('lots_character_mail', ['character' => $character->id], Response::HTTP_SEE_OTHER);
            }
            $draft = [
                'recipient' => mb_substr($draft['recipient'], 0, 50),
                'subject' => mb_substr($draft['subject'], 0, 70),
                'body' => mb_substr($draft['body'], 0, 1200),
            ];
        }
        $before = $request->query->getInt('before') ?: null;
        $messages = $mail->inbox($character, 21, $before);
        $hasOlder = count($messages) > 20;
        $messages = array_slice($messages, 0, 20);
        $response = $this->render('game/mail.html.twig', [
            'character' => $character, 'messages' => $messages, 'csrf' => $csrf, 'draft' => $draft, 'error' => $error,
            'before' => $hasOlder ? $messages[19]['id'] : null, 'older' => $before !== null,
            'unread' => $mail->unread($character),
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/game/{character}/mail/{message<\d+>}', 'lots_character_mail_message', methods: ['GET', 'POST'])]
    public function read(Character $character, int $message, Request $request, CharacterAccess $access, CharacterMail $mail): Response
    {
        $access->requireOwnership($character);
        $entry = $mail->message($character, $message);
        if ($entry === null) {
            throw $this->createNotFoundException();
        }
        $csrf = 'lots-mail-read-' . $character->id . '-' . $message;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $mail->markRead($character, $message);
            return $this->redirectToRoute('lots_character_mail_message',
                ['character' => $character->id, 'message' => $message], Response::HTTP_SEE_OTHER);
        }
        $response = $this->render('game/mail_message.html.twig', ['character' => $character, 'entry' => $entry, 'csrf' => $csrf]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}

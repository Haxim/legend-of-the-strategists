<?php
declare(strict_types=1);

namespace LotGD2\Controller;

use LotGD2\Security\AccountMail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AccountMailController extends AbstractController
{
    #[Route('/account/email/{purpose}', name: 'lots_email_request', requirements: ['purpose' => 'signup|reset'], methods: ['GET', 'POST'])]
    public function requestVerification(Request $request, AccountMail $accounts, string $purpose): Response
    {
        $this->checkAvailability($accounts);
        if ($this->isGranted('ROLE_USER')) {
            return $this->redirectToRoute('lotgd_main');
        }

        $error = null;
        $sent = false;
        $status = 200;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request, 'lots_email_'.$purpose);
            $email = AccountMail::normalize($request->request->getString('email'));

            if ($email === null) {
                $error = 'Enter a valid email address.';
                $status = 422;
            } elseif (!$accounts->request($purpose, $email, $request->getClientIp() ?? 'unknown')) {
                $error = 'Too many requests. Try again later.';
                $status = 429;
            } else {
                $sent = true;
            }
        }

        return $this->page($purpose, $error, $status, sent: $sent);
    }

    #[Route('/account/email/{purpose}/complete', name: 'lots_email_complete', requirements: ['purpose' => 'signup|reset'], methods: ['GET', 'POST'])]
    public function complete(Request $request, AccountMail $accounts, string $purpose): Response
    {
        $this->checkAvailability($accounts);
        if ($this->isGranted('ROLE_USER')) {
            return $this->page($purpose, 'Sign out before opening your email link.', 409);
        }

        if (!$request->isMethod('POST')) {
            return $this->page($purpose, passwordForm: true);
        }

        $this->checkCsrf($request, 'lots_email_complete_'.$purpose);
        $token = $request->request->getString('token');
        if (!$accounts->isPending($purpose, $token)) {
            return $this->page($purpose, 'This link expired or has already been used. Request a new one.', 410);
        }

        $password = $request->request->getString('password');
        if (str_contains($password, "\0") || mb_strlen($password) < 12 || strlen($password) > 72
            || $password !== $request->request->getString('confirm_password')) {
            return $this->page($purpose, 'Use at least 12 characters and no more than 72 bytes. Both passwords must match.', 422, passwordForm: true, token: $token);
        }

        if (!$accounts->complete($purpose, $token, $password, $request->getClientIp() ?? 'unknown')) {
            if ($accounts->isPending($purpose, $token)) {
                return $this->page($purpose, 'This request could not be completed. Try again later.', 429, passwordForm: true, token: $token);
            }

            return $this->page($purpose, 'This link expired or has already been used. Request a new one.', 410);
        }

        $this->addFlash('success', $purpose === AccountMail::SIGNUP ? 'Your email is verified. Sign in to get started.' : 'Your password is updated. Sign in again.');

        return $this->restrict($this->redirectToRoute('lotgd_login', ['legacy' => '1'], 303));
    }

    private function checkAvailability(AccountMail $accounts): void
    {
        if (!$accounts->isAvailable()) {
            throw $this->createNotFoundException();
        }
    }

    private function checkCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid request token.');
        }
    }

    private function page(string $purpose, ?string $error = null, int $status = 200, bool $sent = false, bool $passwordForm = false, string $token = ''): Response
    {
        return $this->restrict($this->render('login/account-mail.html.twig', [
            'purpose' => $purpose,
            'error' => $error,
            'sent' => $sent,
            'password_form' => $passwordForm,
            'token' => $token,
            'allow_request' => $status !== 409,
        ], new Response(status: $status)));
    }

    private function restrict(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}

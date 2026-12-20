<?php

namespace LotGD2\Controller;

use LotGD2\Security\AccountMailSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class LoginController extends AbstractController
{
    #[Route('/login', name: 'lotgd_login')]
    public function index(
        AuthenticationUtils $authenticationUtils,
        Request $request,
        AccountMailSettings $accountMail,
    ): Response {
        if ($this->isGranted("ROLE_USER")) {
            return $this->redirectToRoute("lotgd_main");
        }

        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('login/index.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
            'email_accounts' => $accountMail->isAvailable(),
            'legacy_login' => $request->query->getString('legacy') === '1',
        ]);
    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\User;
use LotGD2\Repository\UserRepository;
use LotGD2\Security\DiscordOAuth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

final class DiscordAuthController extends AbstractController
{
    private const string SessionKey = 'lots.discord.oauth';

    #[Route('/auth/discord', name: 'lots_discord_start', methods: ['POST'])]
    public function start(Request $request, DiscordOAuth $oauth): Response
    {
        if (!$oauth->enabled()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('lots_discord_start', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $account = $this->getUser();
        // An explicit account-link request still shows Discord's consent screen.
        return $this->authorize($request, $oauth, $account instanceof User ? $account->getId() : null,
            reuseApproval: $account === null);
    }

    private function authorize(Request $request, DiscordOAuth $oauth, ?int $accountId, bool $reuseApproval): Response
    {
        $state = bin2hex(random_bytes(32));
        $request->getSession()->set(self::SessionKey, [
            'state' => $state,
            'expires' => time() + 600,
            'account' => $accountId,
            'reuseApproval' => $reuseApproval,
        ]);

        $response = $this->redirect($oauth->authorizeUrl($state, $reuseApproval), Response::HTTP_SEE_OTHER);
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    #[Route('/auth/discord/callback', name: 'lots_discord_callback', methods: ['GET'])]
    public function callback(
        Request $request,
        DiscordOAuth $oauth,
        UserRepository $users,
        EntityManagerInterface $em,
        UserPasswordHasherInterface $hasher,
        Security $security,
    ): Response {
        if (!$oauth->enabled()) {
            throw $this->createNotFoundException();
        }
        $flow = $request->getSession()->remove(self::SessionKey);
        $account = $this->getUser();
        $accountId = $account instanceof User ? $account->getId() : null;

        if (!is_array($flow) || $flow['expires'] < time()
            || $flow['account'] !== $accountId
            || !hash_equals($flow['state'], $request->query->getString('state'))
        ) {
            return $this->fail('The Discord request expired or did not match this session. Try again.');
        }

        $error = $request->query->getString('error');
        $code = $request->query->getString('code');
        if ($code === '' && ($flow['reuseApproval'] ?? false) === true && $account === null
            && in_array($error, ['interaction_required', 'consent_required', 'login_required', 'account_selection_required'], true)
        ) {
            // Use a fresh state and only retry once. Never retry an explicit denial.
            return $this->authorize($request, $oauth, null, reuseApproval: false);
        }
        if ($code === '' || $request->query->has('error')) {
            return $this->fail('Discord authorization was cancelled.');
        }

        try {
            $discordId = $oauth->discordId($code);
        } catch (HttpClientException|\UnexpectedValueException) {
            return $this->fail('Discord sign-in failed. Please try again.');
        }

        try {
            if ($account instanceof User) {
                // Lock this account so that multiple pending link requests cannot replace its identity.
                $linked = $em->getConnection()->transactional(function () use ($account, $discordId, $em, $users): bool {
                    $em->refresh($account, LockMode::PESSIMISTIC_WRITE);
                    $existing = $users->findOneBy(['discordId' => $discordId]);
                    if (($existing && $existing->getId() !== $account->getId())
                        || ($account->getDiscordId() !== null && $account->getDiscordId() !== $discordId)
                    ) {
                        return false;
                    }

                    $account->setDiscordId($discordId);
                    $em->flush();
                    return true;
                });
                if (!$linked) {
                    return $this->fail('This Discord identity or game account is already linked.');
                }

                $this->addFlash('success', 'Discord account linked. Open /lots to choose a character.');
                return $this->redirectToRoute('lotgd_main');
            }

            $user = $users->findOneBy(['discordId' => $discordId]);
            if (!$user) {
                // The legacy Symfony provider uses email as its identifier. Use a reserved,
                // non-deliverable address and a random password, without requesting Discord email.
                $user = (new User())
                    ->setDiscordId($discordId)
                    ->setEmail('discord-' . $discordId . '@accounts.invalid')
                    ->setName('Discord ' . $discordId)
                    ->setRoles(['ROLE_USER']);
                $user->setPassword($hasher->hashPassword($user, bin2hex(random_bytes(32))));
                $em->persist($user);
                $em->flush();
            }
        } catch (UniqueConstraintViolationException) {
            return $this->fail('A matching account was linked at the same time. Start again.');
        }

        $response = $security->login($user, 'form_login', 'main') ?? $this->redirectToRoute('lotgd_main');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }

    #[Route('/logout', name: 'lots_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the Symfony firewall.');
    }

    private function fail(string $message): Response
    {
        $this->addFlash('error', $message);
        $response = $this->redirectToRoute($this->getUser() ? 'lotgd_main' : 'lotgd_login');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}

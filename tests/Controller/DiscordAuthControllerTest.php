<?php
declare(strict_types=1);

namespace LotGD2\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Controller\DiscordAuthController;
use LotGD2\Entity\Mapped\User;
use LotGD2\Repository\UserRepository;
use LotGD2\Security\DiscordOAuth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[CoversClass(DiscordAuthController::class)]
#[CoversClass(DiscordOAuth::class)]
final class DiscordAuthControllerTest extends TestCase
{
    private DiscordAuthController $controller;
    private DiscordOAuth $oauth;
    private RequestStack $requests;
    private Session $session;
    private TokenStorage $tokens;

    protected function setUp(): void
    {
        $this->requests = new RequestStack();
        $this->session = new Session(new MockArraySessionStorage());
        $this->tokens = new TokenStorage();

        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/login');
        $container = new Container();
        $container->set('security.csrf.token_manager', $csrf);
        $container->set('security.token_storage', $this->tokens);
        $container->set('request_stack', $this->requests);
        $container->set('router', $router);
        $this->controller = new DiscordAuthController();
        $this->controller->setContainer($container);
        $this->oauth = new DiscordOAuth('test-client', 'unused-fixture-secret', 'https://game.example.test/auth/discord/callback');
    }

    public function testReturningSignInRequestsExistingIdentifyApproval(): void
    {
        $start = $this->start();
        self::assertSame(303, $start->getStatusCode());
        self::assertSame('discord.com', parse_url($start->headers->get('Location'), PHP_URL_HOST));
        $query = $this->query($start);
        self::assertSame('none', $query['prompt']);
        self::assertSame('identify', $query['scope']);
        self::assertSame('code', $query['response_type']);
        self::assertSame('https://game.example.test/auth/discord/callback', $query['redirect_uri']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $query['state']);
    }

    public function testFirstTimeConsentRetriesOnceWithASeparateState(): void
    {
        $first = $this->query($this->start());
        $retry = $this->returnFromDiscord(['state' => $first['state'], 'error' => 'consent_required']);
        self::assertSame(303, $retry->getStatusCode());
        $second = $this->query($retry);
        self::assertSame('consent', $second['prompt']);
        self::assertNotSame($first['state'], $second['state']);
        self::assertSame('identify', $second['scope']);
        self::assertSame('/login', $this->returnFromDiscord(['state' => $second['state'], 'error' => 'consent_required'])
            ->headers->get('Location'));
    }

    #[TestWith(['access_denied', true])]
    #[TestWith(['consent_required', false])]
    public function testDenialOrUnmatchedStateDoesNotRetry(string $error, bool $matchingState): void
    {
        $query = $this->query($this->start());
        $result = $this->returnFromDiscord(['state' => $matchingState ? $query['state'] : 'different-test-state', 'error' => $error]);
        self::assertSame('/login', $result->headers->get('Location'));
    }

    public function testAccountLinkStillAsksForConsentDirectly(): void
    {
        $user = (new User())->setEmail('player@example.test');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);
        $this->tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        self::assertSame('consent', $this->query($this->start())['prompt']);
    }

    private function start(): Response
    {
        $request = Request::create('/auth/discord', 'POST', ['_token' => 'test-csrf']);
        $request->setSession($this->session);
        return $this->controller->start($request, $this->oauth);
    }

    private function returnFromDiscord(array $parameters): Response
    {
        $request = Request::create('/auth/discord/callback', 'GET', $parameters);
        $request->setSession($this->session);
        $this->requests->push($request);
        return $this->controller->callback($request, $this->oauth, $this->createStub(UserRepository::class),
            $this->createStub(EntityManagerInterface::class), $this->createStub(UserPasswordHasherInterface::class),
            $this->createStub(Security::class));
    }

    private function query(Response $response): array
    {
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        return $query;
    }
}

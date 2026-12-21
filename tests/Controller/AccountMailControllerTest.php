<?php
declare(strict_types=1);

namespace LotGD2\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use LotGD2\Entity\Mapped\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AccountMailControllerTest extends WebTestCase
{
    private array $environment = [];

    private function env(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            $this->environment[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->environment as $key => [$env, $server]) {
            unset($_ENV[$key], $_SERVER[$key]);
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }
    }

    public function testLoginFooterShowsTheCompiledBuildRevision(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $revision = self::getContainer()->getParameter('lots.build_revision');

        if ($revision === null) {
            self::assertSelectorNotExists('[data-build-revision]');
            return;
        }

        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $revision);
        self::assertSelectorTextContains(
            sprintf('.lots-footer [data-build-revision="%s"]', $revision),
            'Build ' . substr($revision, 0, 7),
        );
    }

    public function testFeatureDisabledKeepsLegacySignInAndDiscordPrimary(): void
    {
        $this->env([
            'LOTS_EMAIL_ACCOUNTS_ENABLED' => '0',
            'LOTS_DISCORD_CLIENT_ID' => 'fixture-client',
            'LOTS_DISCORD_CLIENT_SECRET' => 'fixture-secret',
            'LOTS_DISCORD_REDIRECT_URI' => 'https://lots.example.test/discord/callback',
        ]);
        $client = self::createClient();
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('button[type=submit]', 'Sign in with Discord');
        self::assertSelectorNotExists('a[href="/account/email/signup"]');
        self::assertSelectorNotExists('input[name="_password"]');
        $client->request('GET', '/login?legacy=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_password"]');
    }

    public function testOptInWithoutWorkingTransportDoesNotExposeForms(): void
    {
        $this->env(['LOTS_EMAIL_ACCOUNTS_ENABLED' => '1', 'MAILER_DSN' => 'null://null']);
        $client = self::createClient();
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/account/email/signup"]');
        $client->request('GET', '/account/email/signup');
        self::assertResponseStatusCodeSame(404);
    }

    public function testVerifyCreateSignInAndRecoverFromLogin(): void
    {
        $this->env([
            'DATABASE_URL' => 'sqlite:///:memory:',
            'LOTS_EMAIL_ACCOUNTS_ENABLED' => '1',
            'LOTS_EMAIL_FROM' => 'lots@example.test',
            'LOTS_EMAIL_PUBLIC_ORIGIN' => 'https://lots.example.test',
            'MAILER_DSN' => 'smtp://smtp.example.test:587?require_tls=true',
            'LOTS_DISCORD_CLIENT_ID' => 'fixture-client',
            'LOTS_DISCORD_CLIENT_SECRET' => 'fixture-secret',
            'LOTS_DISCORD_REDIRECT_URI' => 'https://lots.example.test/discord/callback',
        ]);
        $client = self::createClient();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $mail = new class implements TransportInterface {
            /** @var list<Email> */
            public array $messages = [];
            public bool $broken = false;
            public function __toString(): string { return 'mail-fixture'; }
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                if ($this->broken) {
                    throw new TransportException('Test transport outage');
                }
                $this->messages[] = $message;

                return null;
            }
        };
        self::getContainer()->set('lots.account_mail_transport', $mail);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $repo = $em->getRepository(User::class);

        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('button[type=submit]', 'Sign in with Discord');
        self::assertSelectorExists('a[href="/account/email/signup"]');
        self::assertSelectorTextContains('.lots-login-divider', 'OR');
        self::assertSelectorTextContains('#lots-email-sign-in', 'Sign in with email');
        self::assertSelectorExists('form.lots-login-form input[type="email"][name="_username"]');
        self::assertSelectorExists('form.lots-login-form input[name="_password"]');
        self::assertSelectorExists('form.lots-login-form + .lots-login-links a[href="/account/email/reset"]');
        $client->clickLink('Create an account');
        $client->submitForm('Send email link', ['email' => 'Player@Example.Test']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role=status]', 'If this address is eligible');
        self::assertSame(0, $repo->count([]));
        self::assertSame('player@example.test', $mail->messages[0]->getTo()[0]->getAddress());

        $signup = self::ticket($mail->messages[0], 'signup');
        $post = self::openTicket($client, $signup, 'Create account');
        $client->request('POST', $post->getUri(), ['token' => $signup['fragment'], '_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $repo->count([]));
        self::openTicket($client, $signup, 'Create account');
        $client->submitForm('Create account', self::password($signup['fragment'], 'too short'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $repo->count([]));
        $client->submitForm('Create account', ['password' => 'my first safe passphrase', 'confirm_password' => 'my first safe passphrase']);
        self::assertResponseRedirects('/login?legacy=1', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('[role=status]', 'Your email is verified');
        self::assertSame(1, $repo->count([]));
        $user = $repo->findOneBy(['email' => 'player@example.test']);
        self::assertNull($user->getDiscordId());
        self::assertSame(['ROLE_USER'], $user->getRoles());

        self::openTicket($client, $signup, 'Create account');
        $client->submitForm('Create account', self::password($signup['fragment'], 'my second safe passphrase'));
        self::assertResponseStatusCodeSame(410);
        $client->request('GET', '/account/email/signup');
        $client->submitForm('Send email link', ['email' => 'PLAYER@example.test']);
        self::assertSelectorTextContains('[role=status]', 'If this address is eligible');
        self::assertCount(1, $mail->messages);

        $client->request('GET', '/login', server: ['HTTP_HOST' => 'lots.example.test', 'HTTPS' => 'on']);
        $client->submit($client->getCrawler()->filter('form.lots-login-form button[type="submit"]')->form(['_username' => 'player@example.test', '_password' => 'my first safe passphrase']));
        self::assertResponseRedirects('/');
        $client->restart();

        // Ordinary legacy and Discord-only accounts cannot be taken over via recovery.
        $legacy = (new User())->setName('Legacy Player')->setEmail('legacy@example.test')->setRoles(['ROLE_USER']);
        $legacy->setPassword($hasher->hashPassword($legacy, 'existing old passphrase'));
        $em->persist($legacy);
        $em->flush();
        foreach (['legacy@example.test', 'unknown@example.test'] as $address) {
            $client->request('GET', '/account/email/reset');
            $client->submitForm('Send email link', ['email' => $address]);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('[role=status]', 'If this address is eligible');
        }
        self::assertCount(1, $mail->messages);

        $client->request('GET', '/account/email/reset', server: ['REMOTE_ADDR' => '192.0.2.1']);
        $client->submitForm('Send email link', ['email' => 'player@example.test'], serverParameters: ['REMOTE_ADDR' => '192.0.2.1']);
        $reset = self::ticket($mail->messages[1], 'reset');
        // A second, still-unexpired reset issued against the old password cannot replace the first.
        $db = $em->getConnection();
        $sibling = $db->fetchAssociative('SELECT * FROM account_mail_ticket');
        $staleCode = str_repeat('e', 64);
        $sibling['digest'] = hash('sha256', $staleCode);
        $db->insert('account_mail_ticket', $sibling);
        $expiredCode = str_repeat('d', 64);
        $sibling['digest'] = hash('sha256', $expiredCode);
        $sibling['expires_at'] = time() - 1;
        $db->insert('account_mail_ticket', $sibling);
        $client->request('GET', '/account/email/reset', server: ['REMOTE_ADDR' => '192.0.2.2']);
        $client->submitForm('Send email link', ['email' => 'player@example.test'], serverParameters: ['REMOTE_ADDR' => '192.0.2.2']);
        self::assertCount(2, $mail->messages, 'Address limit applies across IP addresses and purposes.');

        self::openTicket($client, $reset, 'Save password');
        $client->submitForm('Save password', self::password($reset['fragment'], 'another long safe password'));
        self::assertResponseRedirects('/login?legacy=1', 303);
        $em->clear();
        $user = $repo->findOneBy(['email' => 'player@example.test']);
        self::assertFalse($hasher->isPasswordValid($user, 'my first safe passphrase'));
        self::assertTrue($hasher->isPasswordValid($user, 'another long safe password'));
        self::openTicket($client, $reset, 'Save password');
        $client->submitForm('Save password', self::password($reset['fragment'], 'a replayed safe password'));
        self::assertResponseStatusCodeSame(410);
        foreach ([$staleCode, $expiredCode] as $code) {
            self::openTicket($client, $reset, 'Save password');
            $client->submitForm('Save password', self::password($code, 'a different safe password'));
            self::assertResponseStatusCodeSame(410);
        }
        $client->request('GET', 'https://lots.example.test/login?legacy=1');
        $client->submit($client->getCrawler()->filter('form.lots-login-form button[type="submit"]')->form(['_username' => 'player@example.test', '_password' => 'another long safe password']));
        self::assertResponseRedirects('/');
        $client->restart();

        $mail->broken = true;
        $client->request('GET', '/account/email/signup');
        $client->submitForm('Send email link', ['email' => 'outage@example.test']);
        self::assertSelectorTextContains('[role=status]', 'If this address is eligible');
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM account_mail_ticket'));
        self::assertSame(2, $repo->count([]));
    }

    private static function ticket(Email $message, string $purpose): array
    {
        self::assertSame(1, preg_match('~https://lots\.example\.test/account/email/'.$purpose.'/complete#[0-9a-f]{64}~', $message->getTextBody(), $m));

        return parse_url($m[0]);
    }

    private static function openTicket(KernelBrowser $client, array $ticket, string $button): \Symfony\Component\DomCrawler\Form
    {
        $page = $client->request('GET', 'https://'.$ticket['host'].$ticket['path']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringNotContainsString($ticket['fragment'], $client->getResponse()->getContent());

        return $page->selectButton($button)->form();
    }

    private static function password(string $token, string $password): array
    {
        return ['token' => $token, 'password' => $password, 'confirm_password' => $password];
    }
}

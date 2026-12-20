<?php
declare(strict_types=1);

namespace LotGD2\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CharacterCreationTest extends WebTestCase
{
    public function testCreatingACharacterClosesTheFormAndReloadsTheRoster(): void
    {
        // Keep this test isolated from the MariaDB used for the release's migration smoke test.
        $env = $_ENV['DATABASE_URL'] ?? null;
        $server = $_SERVER['DATABASE_URL'] ?? null;
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        try {
            $client = self::createClient();
            $client->disableReboot();
            self::$kernel->getContainer()->set(DiceBagInterface::class, new DiceBag());
            $em = self::getContainer()->get(EntityManagerInterface::class);
            (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
            $user = (new User())->setEmail('roster@example.test')->setName('Roster Test')
                ->setPassword('unused')->setRoles(['ROLE_USER'])->setDiscordId('123456789012345678');
            $em->persist($user);
            $em->flush();
            $client->loginUser($user);

            $page = $client->request('GET', '/');
            self::assertResponseIsSuccessful();
            $styles = $page->filter('link[rel="stylesheet"]')
                ->each(static fn ($link) => $link->attr('href'));
            $skin = preg_grep('~^/lots/game\.css\?v=[a-f0-9]{16}$~', $styles);
            self::assertCount(1, $skin, 'Browser/CDN must get a new URL when the game skin changes.');
            $form = $page->filter('dialog.lots-character-modal [data-live-props-value]');
            self::assertCount(1, $form);
            $url = rtrim($form->attr('data-live-url-value'), '/') . '/save';
            $props = json_decode($form->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
            $submit = static function (string $name) use ($client, $url, $props): void {
                $client->request('POST', $url, ['data' => json_encode([
                    'props' => $props, 'updated' => ['character.name' => $name],
                ], JSON_THROW_ON_ERROR)], server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html']);
            };

            $submit('');
            self::assertResponseStatusCodeSame(422);
            self::assertNull($client->getResponse()->headers->get('X-Live-Redirect'));
            self::assertSame(0, $em->getRepository(Character::class)->count([]));

            $submit(str_repeat('a', 51));
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.modal-body', '50 characters or fewer');
            self::assertSame(0, $em->getRepository(Character::class)->count([]));

            foreach (['corey_hogan', 'Carter'] as $reserved) {
                $submit($reserved);
                self::assertResponseStatusCodeSame(422);
                self::assertSelectorTextContains('.modal-body', 'That name’s spoken for. Pick another.');
                self::assertSelectorExists('#character_name[aria-invalid="true"][aria-describedby~="character_name_error1"]');
                self::assertSame(0, $em->getRepository(Character::class)->count([]));
            }

            $submit('Casey Example');
            self::assertResponseStatusCodeSame(204);
            self::assertResponseHeaderSame('X-Live-Redirect', '1');
            self::assertResponseHeaderSame('Location', '/');

            $roster = $client->request('GET', '/');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $roster->filter('dialog[open]'));
            self::assertSelectorTextContains('.lots-roster-grid', 'Casey Example');
            self::assertSelectorTextContains('.lots-roster-tools', '4 of 5 character slots available');
            self::assertSame(1, $em->getRepository(Character::class)->count([]));

            $submit('Casey Example');
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.modal-body', 'That name is already taken');
            self::assertSame(1, $em->getRepository(Character::class)->count([]));
        } finally {
            self::ensureKernelShutdown();
            if ($env === null) {
                unset($_ENV['DATABASE_URL']);
            } else {
                $_ENV['DATABASE_URL'] = $env;
            }
            if ($server === null) {
                unset($_SERVER['DATABASE_URL']);
            } else {
                $_SERVER['DATABASE_URL'] = $server;
            }
        }
    }
}

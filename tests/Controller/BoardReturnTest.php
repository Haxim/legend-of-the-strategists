<?php
declare(strict_types=1);

namespace LotGD2\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\GameLoop;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Security\PatronRoomAccess;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class BoardReturnTest extends WebTestCase
{
    #[DataProvider('returnScreens')]
    public function testAuxiliaryScreenHasAVisibleReturnControl(
        string $location, string $title, string $suffix, string $label, bool $inbox = false, bool $patronRoom = false,
    ): void
    {
        $env = $_ENV['DATABASE_URL'] ?? null;
        $server = $_SERVER['DATABASE_URL'] ?? null;
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        try {
            $client = self::createClient();
            $client->disableReboot();
            $container = self::getContainer();
            $container->set(DiceBagInterface::class, new DiceBag());
            $em = $container->get(EntityManagerInterface::class);
            (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
            $db = $em->getConnection();
            // Production migration tables are not managed by ORM SchemaTool.
            $db->executeStatement('CREATE TABLE IF NOT EXISTS character_presence (character_id INTEGER PRIMARY KEY, last_active INTEGER)');
            $db->executeStatement('CREATE TABLE IF NOT EXISTS campaign_sleep (character_id INTEGER PRIMARY KEY, started_at INTEGER)');
            $db->executeStatement('CREATE TABLE IF NOT EXISTS lots_mail (id INTEGER PRIMARY KEY, recipient_id INTEGER, sender_name TEXT, subject TEXT, body TEXT, posted_at INTEGER, read_at INTEGER, system_message INTEGER)');
            $user = (new User())->setEmail('navigation@example.test')->setName('Navigation Test')
                ->setPassword('unused')->setRoles(['ROLE_USER']);
            if ($patronRoom) {
                $user->setDiscordId('123456789123456789');
                $container->set(PatronRoomAccess::class, new PatronRoomAccess(
                    new MockHttpClient(new MockResponse('{"allowed":true}')), 'http://discord:9797', 'test-secret',
                ));
            }
            $scene = new Scene(title: $title, description: 'Test location', properties: ['lots.location' => $location]);
            $character = new Character(name: 'Navigation Test', level: 3);
            $character->account = $user;
            $stage = new Stage(owner: $character, title: $scene->title, scene: $scene);
            if ($patronRoom) {
                $stage->setProperty(PatronRoomAccess::INSIDE, true);
            }
            $character->stage = $stage;
            foreach ([$user, $scene, $character, $stage] as $item) $em->persist($item);
            $em->flush();
            $db->insert('character_presence', ['character_id' => $character->id, 'last_active' => time()]);
            $db->insert('lots_mail', ['id' => 1, 'recipient_id' => $character->id,
                'sender_name' => 'Test Sender', 'subject' => 'Test note', 'body' => 'Test message',
                'posted_at' => time(), 'read_at' => null, 'system_message' => 0]);
            $game = $this->createStub(GameLoop::class);
            $game->method('getStage')->willReturnCallback(static fn (Character $c): Stage => $c->stage);
            $game->method('setCharacter')->willReturnSelf();
            $container->set('lotgd2.game_loop', $game);
            $client->loginUser($user);
            $page = $client->request('GET', '/game/' . $character->id . $suffix);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main a.lots-screen-return.lots-control-primary', $label);
            $return = $page->filter('main a.lots-screen-return')->link();
            $page = $client->click($return);
            self::assertResponseIsSuccessful();
            if ($inbox) {
                self::assertSelectorTextContains('main h1', 'Character Mail');
                $page = $client->click($page->filter('main a.lots-screen-return')->link());
                self::assertResponseIsSuccessful();
            }
            self::assertSelectorTextContains('#lots-scene-title', $title);
            self::assertSelectorTextContains('#lots-actions .lots-action-links a:last-child', 'Mail (1 unread)');
            if ($patronRoom) {
                self::assertSelectorTextContains('#lots-actions .lots-action-links a:first-child', 'Back Room Board');
            }
        } finally {
            self::ensureKernelShutdown();
            if ($env === null) unset($_ENV['DATABASE_URL']); else $_ENV['DATABASE_URL'] = $env;
            if ($server === null) unset($_SERVER['DATABASE_URL']); else $_SERVER['DATABASE_URL'] = $server;
        }
    }
    public static function returnScreens(): iterable
    {
        yield 'flower board' => ['flowers', 'Field of Flowers', '/board/flowers', 'Back to Field of Flowers'];
        yield 'campaign standings' => ['village', 'The Public Square', '/who', 'Back to Public Square'];
        yield 'mail inbox' => ['inn', 'Chester’s', '/mail', 'Back to game'];
        yield 'Patreon back room' => ['inn', 'Patreon Back Room', '/mail', 'Back to game', false, true];
        yield 'Stalkinghorse board menu' => ['stalkinghorse', 'Stalkinghorse Tavern', '/mail', 'Back to game'];
        yield 'mail message and inbox' => ['inn', 'Chester’s', '/mail/1', 'Back to inbox', true];
    }
}

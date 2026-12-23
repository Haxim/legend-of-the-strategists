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
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CampaignStandingsTest extends WebTestCase
{
    public function testActualWebRosterProfileMailAndAccess(): void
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
            $db->executeStatement('CREATE TABLE IF NOT EXISTS lots_mail (id INTEGER PRIMARY KEY, recipient_id INTEGER, sender_name TEXT, subject TEXT, body TEXT, posted_at INTEGER, read_at INTEGER, system_message INTEGER)');
            $user = (new User())->setEmail('standings@example.test')->setName('Standings Test')->setPassword('unused')->setRoles(['ROLE_USER']);
            $other = (new User())->setEmail('rival@example.test')->setName('Rival Account')->setPassword('unused')->setRoles(['ROLE_USER']);
            $square = new Scene(title:'The Public Square', description:'Square', properties:['lots.location'=>'village']);
            $exile = new Scene(title:'Political Purgatory', description:'Exile', properties:['lots.location'=>'graveyard']);
            $player = new Character(name:'Riley', level:3, properties:['race'=>['name'=>'Green']]);
            $player->account = $user;
            $rival = new Character(name:'Morgan', level:5, properties:['dragonCounter'=>1,'race'=>['name'=>'Liberal'],
                'lots.publicBio'=>'<script>not executable</script>', 'gold'=>999999, 'weapon'=>'private tactic']);
            $rival->account = $other;
            $npc = new Character(name:'Hidden NPC', level:15);
            $stage = new Stage(owner:$player, title:$square->title, scene:$square);
            $player->stage = $stage;
            foreach ([$user,$other,$square,$exile,$player,$rival,$npc,$stage] as $object) $em->persist($object);
            $em->flush();
            $db->insert('character_presence', ['character_id'=>$player->id,'last_active'=>time()]);
            $game = $this->createStub(GameLoop::class);
            $game->method('getStage')->willReturnCallback(static fn (Character $c): Stage => $c->stage);
            $game->method('setCharacter')->willReturnSelf();
            $container->set('lotgd2.game_loop', $game);
            $client->loginUser($user);
            $url = '/game/' . $player->id . '/who';
            $page = $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1','Campaign Standings');
            self::assertSelectorExists('link[rel="icon"][href^="/favicon.ico?v="]');
            self::assertSelectorExists('link[rel="icon"][href^="/lots/favicon-32.png?v="][sizes="32x32"]');
            self::assertSelectorExists('link[rel="apple-touch-icon"][href^="/lots/apple-touch-icon.png?v="]');

            self::assertSame(['Morgan','Riley'], $page->filter('.lots-standing-name a')->each(static fn ($node) => $node->text()));
            self::assertSelectorTextNotContains('main','Hidden NPC');
            self::assertSelectorTextNotContains('main','private tactic');
            $client->request('GET',$url.'?view=active');
            self::assertSelectorTextNotContains('main','Morgan');
            $client->request('GET',$url.'?q=MoRg');
            self::assertSelectorTextContains('.lots-standing-name','Morgan');
            self::assertSelectorTextNotContains('.lots-standing-name','Riley');
            $client->request('GET',$url.'?view=legends');
            self::assertSelectorTextContains('h1','Hall of Political Legends');
            self::assertSelectorTextNotContains('main','Riley');
            $page = $client->request('GET',$url.'/'.$rival->id);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1','Morgan');
            self::assertSelectorTextContains('.lots-comment-text','<script>not executable</script>');
            self::assertSame(0,$page->filter('.lots-profile-card script')->count());
            self::assertSelectorTextNotContains('main','999999');
            self::assertSelectorNotExists('#lots-profile-bio');
            $client->click($page->selectLink('Write a note')->link());
            self::assertResponseIsSuccessful();
            self::assertInputValueSame('recipient','Morgan');
            $client->request('GET',$url.'/'.$npc->id);
            self::assertResponseStatusCodeSame(404);
            $page = $client->request('GET',$url.'/'.$player->id);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#lots-profile-bio');
            $form = $page->selectButton('Save bio')->form(['bio'=>'Only public campaign info.']);
            $client->submit($form);
            self::assertResponseRedirects();
            $page = $client->followRedirect();
            self::assertSelectorTextSame('#lots-profile-bio','Only public campaign info.');
            $token = $page->filter('input[name="_token"]')->attr('value');
            $client->request('POST',$url.'/'.$rival->id,['_token'=>$token,'bio'=>'Not allowed']);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET','/game/'.$rival->id.'/who');
            self::assertResponseStatusCodeSame(403);
            $em->clear();
            $current = $em->find(Character::class, $player->id);
            $current->stage->scene = $em->find(Scene::class, $exile->id);
            $em->flush();
            $client->request('GET',$url);
            self::assertResponseRedirects('/game/'.$player->id.'/stage');
        } finally {
            self::ensureKernelShutdown();
            if ($env === null) unset($_ENV['DATABASE_URL']); else $_ENV['DATABASE_URL'] = $env;
            if ($server === null) unset($_SERVER['DATABASE_URL']); else $_SERVER['DATABASE_URL'] = $server;
        }
    }
}

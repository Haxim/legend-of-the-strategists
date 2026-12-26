<?php
declare(strict_types=1);

namespace LotGD2\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\GameLoop;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Stage\ActionService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlayerFightPresentationTest extends WebTestCase
{
    public function testWebStageRendersRivalChoicesFightMetersAndResult(): void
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
            $em->getConnection()->executeStatement('CREATE TABLE IF NOT EXISTS lots_mail (id INTEGER PRIMARY KEY, recipient_id INTEGER, sender_name TEXT, subject TEXT, body TEXT, posted_at INTEGER, read_at INTEGER, system_message INTEGER)');
            $user = (new User())->setEmail('pvp@example.test')->setName('Fight Test')->setPassword('unused')->setRoles(['ROLE_USER']);
            $scene = new Scene(title: 'The Public Square', description: 'Town entrance', properties: ['lots.location' => 'village']);
            $character = new Character(name: 'Fight Test', level: 4, properties: [HealthHandler::HealthPropertyName => 31]);
            $character->account = $user;
            $stage = new Stage(owner: $character, title: 'Sleeping Rivals', scene: $scene);
            $character->stage = $stage;
            foreach ([$user, $scene, $character, $stage] as $item) $em->persist($item);
            $em->flush();
            $actions = new ActionService();
            $actions->resetActionGroups($stage);
            $stage->addActionGroup(new ActionGroup(CampaignRest::RIVAL_MENU, 'Eligible rivals', actions: [
                new Action($scene, 'Challenge Crazy the Canuck (Lv 4)', ['lots.rest' => 'raid-fields']),
                new Action($scene, 'Return to the Public Square', ['lots.rest' => 'return-fields']),
            ]));
            $stage->addParagraph(new Paragraph('lots.rest.message', 'Choose a rival from the menu.'));
            $em->flush();
            $game = $this->createStub(GameLoop::class);
            $game->method('getStage')->willReturnCallback(static fn (Character $c): Stage => $c->stage);
            $game->method('setCharacter')->willReturnSelf();
            $game->method('getCharacter')->willReturn($character);
            $container->set('lotgd2.game_loop', $game);
            $client->loginUser($user);
            $path = '/game/' . $character->id . '/stage';
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#lots-actions', 'Challenge Crazy the Canuck');
            self::assertSelectorTextContains('#lots-actions nav ul li:last-child', 'Return to the Public Square');
            self::assertStringNotContainsString('Town entrance', $client->getResponse()->getContent());
            $em->clear();
            $character = $em->find(Character::class, $character->id);
            $stage = $character->stage;
            $scene = $stage->scene;
            $stage->clear();
            $actions->resetActionGroups($stage);
            $stage->title = 'Player Fight';
            $stage->setProperty('lots.restDuel', ['name' => 'Crazy the Canuck', 'level' => 4, 'hp' => 26, 'max' => 40,
                'round' => 1, 'exchanges' => [['round' => 1, 'message' => 'Your argument lands for 12; their reply costs you 9 credibility.']]]);
            $stage->addParagraph(new Paragraph('lots.rest.message', 'Your argument lands for 12; their reply costs you 9 credibility. Crazy the Canuck has 26 credibility left.'));
            $stage->addAction(ActionGroup::EMPTY, new Action($scene, 'Attack', ['lots.rest' => 'duel-attack']));
            $stage->addAction(ActionGroup::EMPTY, new Action($scene, 'Withdraw', ['lots.rest' => 'duel-flee']));
            $em->flush();
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.lots-battle-fighters [role="progressbar"][aria-label="Your credibility"][aria-valuenow="31"]');
            self::assertSelectorExists('.lots-battle-fighters [role="progressbar"][aria-label="Crazy the Canuck: credibility"][aria-valuenow="26"]');
            self::assertSelectorTextContains('.lots-battle-log', 'Round 1');
            self::assertSelectorTextContains('.lots-battle-log', 'their reply');
            $em->clear();
            $character = $em->find(Character::class, $character->id);
            $stage = $character->stage;
            $scene = $stage->scene;
            $stage->clear();
            $actions->resetActionGroups($stage);
            $stage->setProperty('lots.restDuel', false);
            $stage->title = 'Player Fight Result';
            $stage->addParagraph(new Paragraph('lots.rest.message', 'You won the player fight.'));
            $stage->addActionGroup(new ActionGroup(CampaignRest::RIVAL_MENU, 'Navigation', actions: [
                new Action($scene, 'Return to the Public Square', ['lots.rest' => 'return-fields']),
            ]));
            $em->flush();
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#lots-scene-title', 'Player Fight Result');
            self::assertSelectorTextContains('#lots-scene', 'You won the player fight.');
            self::assertStringNotContainsString('Town entrance', $client->getResponse()->getContent());
            self::assertSelectorNotExists('.lots-battle-fighters');
        } finally {
            self::ensureKernelShutdown();
            if ($env === null) unset($_ENV['DATABASE_URL']); else $_ENV['DATABASE_URL'] = $env;
            if ($server === null) unset($_SERVER['DATABASE_URL']); else $_SERVER['DATABASE_URL'] = $server;
        }
    }
}

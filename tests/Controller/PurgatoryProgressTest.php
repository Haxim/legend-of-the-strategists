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
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PurgatoryProgressTest extends WebTestCase
{
    public function testPurgatoryShowsSupportInsteadOfExperienceAndLivingStageShowsExperience(): void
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
            $user = (new User())->setEmail('support@example.test')->setName('Support Test')
                ->setPassword('unused')->setRoles(['ROLE_USER']);
            $scene = new Scene(title: 'Political Purgatory', description: 'Test Purgatory', properties: ['lots.location' => 'graveyard']);
            $character = new Character(name: 'Support Test', level: 3, properties: [
                HealthHandler::HealthPropertyName => 0,
                StatsHandler::ExperiencePropertyName => 543,
                PoliticalWorldTemplate::FAVOUR => 12,
            ]);
            $character->account = $user;
            $stage = new Stage(owner: $character, title: $scene->title, scene: $scene);
            $character->stage = $stage;
            foreach ([$user, $scene, $character, $stage] as $item) {
                $em->persist($item);
            }
            $em->flush();
            // Exercise the production web rendering without MySQL-specific presence and lock queries.
            $game = $this->createStub(GameLoop::class);
            $game->method('getStage')->willReturnCallback(static fn (Character $c): Stage => $c->stage);
            $game->method('setCharacter')->willReturnSelf();
            $container->set('lotgd2.game_loop', $game);
            $client->loginUser($user);

            $path = '/game/' . $character->id . '/stage';
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('label[for="lots-experience"]', 'Comeback Support');
            self::assertSelectorTextContains('label[for="lots-experience"]', '12 / 100');
            self::assertSelectorExists('progress#lots-experience[value="12"][max="100"]');

            $character->setProperty(PoliticalWorldTemplate::FAVOUR, 104);
            $em->flush();
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('label[for="lots-experience"]', '104 / 100');
            self::assertSelectorExists('progress#lots-experience[value="100"][max="100"]');

            $em->clear();
            $character = $em->find(Character::class, $character->id);
            $character->stage->scene->setProperty('lots.location', 'village');
            $character->setProperty(HealthHandler::HealthPropertyName, 30);
            $em->flush();
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('label[for="lots-experience"]', 'Experience');
            self::assertSelectorTextContains('label[for="lots-experience"]', '543 /');
            self::assertStringNotContainsString('Comeback Support', $client->getResponse()->getContent());
        } finally {
            self::ensureKernelShutdown();
            if ($env === null) unset($_ENV['DATABASE_URL']); else $_ENV['DATABASE_URL'] = $env;
            if ($server === null) unset($_SERVER['DATABASE_URL']); else $_SERVER['DATABASE_URL'] = $server;
        }
    }
}

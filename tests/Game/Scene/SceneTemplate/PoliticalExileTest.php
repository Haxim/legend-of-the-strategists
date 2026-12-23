<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Event\SimpleStageParameterEvent;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\Battle\BattleStateStatusEnum;
use LotGD2\Game\Battle\BattleTurn;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\ExpressionService;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\BuffHandler;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneAttachment\BattleAttachment;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneService;
use LotGD2\Game\Scene\SceneTemplate\FightTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Game\Stage\ContextManager;
use LotGD2\Repository\AttachmentRepository;
use LotGD2\Repository\CreatureRepository;
use LotGD2\Repository\SceneRepository;
use LotGD2\Twig\ParseRuntime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

final class PoliticalExileTest extends KernelTestCase
{
    private HealthHandler $health;
    private FightTemplate $fight;
    private Battle $battle;
    private Stage $stage;
    private Scene $scene;
    private ActionService $actions;
    private SceneRenderer $renderer;
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $game = $this->createStub(GameStateService::class);
        $logger = new NullLogger();
        $dice = new DiceBag(19);
        // Defender survives a real hit: outgoing 4-1, incoming 2-0.
        $damageDice = $this->createStub(DiceBagInterface::class);
        $damageDice->method('pseudoBell')->willReturnOnConsecutiveCalls(4, 1, 2, 0);
        $dispatcher = $this->dispatcher = new EventDispatcher();
        $handlers = new HandlerRegistry();
        $this->health = new HealthHandler($game, $logger);
        $equipment = $this->createStub(EquipmentHandler::class);
        $handlers->addHandler(HealthHandler::class, $this->health);
        $handlers->addHandler(EquipmentHandler::class, $equipment);
        $handlers->addHandler(StatsHandler::class, new StatsHandler($logger, $equipment));
        $handlers->addHandler(DragonCounterHandler::class, $this->createStub(DragonCounterHandler::class));
        $handlers->addHandler(BuffHandler::class, new BuffHandler($logger, $dice, new ExpressionService($logger, $handlers)));
        $this->actions = new ActionService();
        $this->renderer = new SceneRenderer(
            $this->createStub(SceneRepository::class), $dice, $this->actions, $logger,
            $this->createStub(SceneService::class), new ExpressionService($logger, $handlers), $handlers
        );
        $attachments = $this->createStub(AttachmentRepository::class);
        $attachments->method('__call')->willReturn(new Attachment('Battle', BattleAttachment::class));
        $this->battle = new Battle($logger, null, $dispatcher, new ObjectNormalizer(),
            new BattleTurn($damageDice, $logger), $this->renderer,
            $this->actions, $attachments, $dice, $handlers);
        $this->fight = new FightTemplate($this->createStub(Security::class), $logger, $dispatcher, $attachments,
            $dice, $this->createStub(CreatureRepository::class), $this->battle, $handlers,
            $this->createStub(SpecialService::class), $game, new CampaignContent($handlers, $dice));
        $this->scene = new Scene(title: 'Political Purgatory', templateConfig: [
            'specialChance' => 0, 'searchFightAction' => 'Find a rival',
        ], templateClass: FightTemplate::class);
        $this->scene->setProperty('lots.location', 'graveyard');
        $character = new Character(name: 'Rookie', level: 1, properties: ['health' => 0, 'turns' => 17]);
        $this->stage = new Stage(owner: $character, scene: $this->scene);
        $character->stage = $this->stage;
        $this->actions->resetActionGroups($this->stage);
    }

    public function testLevelOneStartsAtSixtySpiritAndSurvivesARealRoundAfterPersistence(): void
    {
        self::assertSame(['hp' => 60, 'max' => 60, 'turns' => 10, 'turnMax' => 10, 'support' => 0, 'supportMax' => 100], $this->health->getExileMeters($this->stage));
        $this->useAction('search');
        $attack = $this->actions->getActionById($this->stage, Battle::FightActionAttack);
        self::assertInstanceOf(Action::class, $attack);
        self::bootKernel();
        // The action and stage payload are JSON documents in the real database.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $type = Type::getType('json_document');
        $platform = new SQLitePlatform();
        $attack = $type->convertToPHPValue($type->convertToDatabaseValue([$attack], $platform), $platform)[0];
        $battle = $attack->getParameter('battleState');
        self::assertInstanceOf(BattleState::class, $battle);
        self::assertTrue($battle->exile);
        self::assertSame(60, $battle->goodGuy->health);
        self::assertSame(60, $battle->goodGuy->maxHealth);
        self::assertSame(4, $battle->goodGuy->attack);
        self::assertSame(4, $battle->goodGuy->defense);
        self::assertSame(2, $battle->badGuy->defense);
        self::assertSame(9, $this->health->getExileTurns($this->stage->owner));

        $attack->setParameter('surprise', false);
        $this->battle->onBeforeSameSceneChange(new StageChangeEvent($this->stage, $attack, $this->scene));
        self::assertSame(BattleStateStatusEnum::Undecided, $battle->result);
        self::assertSame(58, $battle->goodGuy->health);
        self::assertSame(['hp' => 58, 'max' => 60, 'turns' => 9, 'turnMax' => 10, 'support' => 0, 'supportMax' => 100], $this->health->getExileMeters($this->stage));
        self::assertSame(0, $this->health->getHealth($this->stage->owner));
        self::assertSame(17, $this->health->getTurns($this->stage->owner));
    }

    public function testExhaustedSpiritCanBeRestoredWithoutResurrectionUsingEarnedSupport(): void
    {
        $character = $this->stage->owner;
        $this->health->setSpirit($character, 0);
        $character->setProperty(PoliticalWorldTemplate::FAVOUR, 12);
        self::assertSame(12, $this->health->getExileMeters($this->stage)['support']);
        $this->useAction();
        self::assertArrayNotHasKey(FightTemplate::ActionGroupSearch, $this->stage->actionGroups);
        $actions = $this->stage->actionGroups[ActionGroup::EMPTY]->getActions();
        $restore = array_find($actions, static fn (Action $action): bool => $action->getParameter('op') === 'restore-spirit');
        self::assertSame('Restore relevance (10 Comeback Support)', $restore?->title);

        $this->useAction('restore-spirit');
        self::assertSame(60, $this->health->getSpirit($character));
        self::assertSame(0, $this->health->getHealth($character));
        self::assertSame(2, $character->getProperty(PoliticalWorldTemplate::FAVOUR));
        self::assertSame(2, $this->health->getExileMeters($this->stage)['support']);
        self::assertSame(10, $this->health->getExileTurns($character));
        self::assertArrayHasKey(FightTemplate::ActionGroupSearch, $this->stage->actionGroups);
    }

    public function testLivingScenesDoNotExposeSpiritAndCannotRedeemSupport(): void
    {
        $this->scene->setProperty('lots.location', 'forest');
        $this->stage->owner->setProperty(PoliticalWorldTemplate::FAVOUR, 12);
        $this->health->setSpirit($this->stage->owner, 0);
        self::assertNull($this->health->getExileMeters($this->stage));

        $this->useAction('restore-spirit');
        self::assertSame(0, $this->health->getSpirit($this->stage->owner));
        self::assertSame(12, $this->stage->owner->getProperty(PoliticalWorldTemplate::FAVOUR));
    }

    public function testWildernessKeepsHealAndTownAfterSuccessfulWithdrawal(): void
    {
        $this->scene->setProperty('lots.location', 'forest');
        $this->scene->title = 'The Political Wilderness';
        $this->scene->description = 'The Wilderness.';
        $town = new Scene(title: 'The Public Square');
        $town->id = 13;
        $town->setProperty('lots.location', 'village');
        $healer = new Scene(title: 'Crisis Management');
        $healer->id = 14;
        $healer->setProperty('lots.location', 'healer');
        $town->connectTo($this->scene)->id = 15;
        $this->scene->connectTo($healer)->id = 16;
        $character = $this->stage->owner;
        $this->health->setHealth($character, 6);
        $this->renderer->addActions($this->stage, $this->scene);
        self::assertSame(['Crisis Management', 'The Public Square'], array_values(array_column(
            $this->stage->actionGroups[SceneRenderer::WILDERNESS_ROUTES]->getActions(), 'title'
        )));

        $this->useAction('search');
        $flee = $this->actions->getActionById($this->stage, Battle::FightActionFlee);
        self::assertInstanceOf(Action::class, $flee);
        self::assertNull($this->actions->getActionById($this->stage, 'lots.location.healer'));
        $this->dispatcher->addListener(Battle::OnFightFlee,
            static function (SimpleStageParameterEvent $event): void { $event->params['success'] = true; });
        $this->dispatcher->addListener(Battle::OnFightFled, $this->fight->onFightFled(...));

        $this->battle->onBeforeSameSceneChange(new StageChangeEvent($this->stage, $flee, $this->scene));

        self::assertSame('You withdrew from the encounter.',
            $this->stage->paragraphs['lotgd.paragraph.DefaultFightTrait.onFlightFlee']->text);
        $groups = $this->stage->actionGroups;
        self::assertLessThan($groups[SceneRenderer::WILDERNESS_ROUTES]->getWeight(),
            $groups[FightTemplate::ActionGroupSearch]->getWeight());
        self::assertSame(['lots.location.healer', 'lots.location.village'], array_values(array_column(
            $groups[SceneRenderer::WILDERNESS_ROUTES]->getActions(), 'reference'
        )));
        self::assertSame(14, $this->actions->getActionById($this->stage, 'lots.location.healer')?->sceneId);
        self::assertSame(13, $this->actions->getActionById($this->stage, 'lots.location.village')?->sceneId);
        self::assertSame(6, $this->health->getHealth($character));
    }

    public function testWildernessNarrationShowsTheOpponentAndOpeningTactic(): void
    {
        $this->scene->setProperty('lots.location', 'forest');
        $this->health->setHealth($this->stage->owner, 10);
        $this->useAction('search');
        $attack = $this->actions->getActionById($this->stage, Battle::FightActionAttack);
        self::assertInstanceOf(Action::class, $attack);
        $opponent = $attack->getParameter('battleState')->badGuy;
        self::assertNotEmpty($opponent->name);
        self::assertNotEmpty($opponent->weapon);

        self::bootKernel();
        self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $type = Type::getType('json_document');
        $platform = new SQLitePlatform();
        $parser = new ParseRuntime(new NullLogger(), $this->createStub(ContextManager::class));
        $render = function (string $id) use ($type, $platform, $parser): string {
            $paragraph = $type->convertToPHPValue(
                $type->convertToDatabaseValue([$this->stage->paragraphs[$id]], $platform), $platform
            )[0];
            return html_entity_decode(strip_tags($parser->parse($paragraph->text, $paragraph->context)));
        };

        $opening = $render('lotgd2.paragraph.fightTemplate.encounter');
        self::assertStringContainsString($opponent->name, $opening);
        self::assertStringContainsString($opponent->weapon, $opening);

        $this->battle->onBeforeSameSceneChange(new StageChangeEvent($this->stage, $attack, $this->scene));
        self::assertStringContainsString('You are in an encounter with ' . $opponent->name . '.',
            $render('lotgd2.paragraph.DefaultFightTrait.FightMessage'));
    }

    private function useAction(?string $operation = null): void
    {
        $this->actions->resetActionGroups($this->stage);
        $action = new Action($this->scene, parameters: ['op' => $operation]);
        $this->fight->setSceneChangeParameter($this->stage, $action, $this->scene);
        $this->fight->onSceneChange();
    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Paragraph;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\GameLoop;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Rest\PvpChallengeLock;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Kernel;
use LotGD2\Repository\SceneRepository;
use LotGD2\Security\PatronRoomAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[CoversClass(GameLoop::class)]
class GameLoopOnboardingTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFirstPlayOpensSetupAndRefreshKeepsIt(bool $freshStage): void
    {
        $character = new Character();
        $village = new Scene();
        $village->setProperty('lots.location', 'village');
        $stage = new Stage(owner: $character, scene: $village);
        if (!$freshStage) {
            $character->stage = $stage;
        }

        $renderer = $this->createMock(SceneRenderer::class);
        $renderer->expects($freshStage ? $this->once() : $this->never())->method('renderDefault')
            ->willReturnCallback(static function (Character $character) use ($stage): Stage {
                return $character->stage = $stage;
            });

        $newDay = $this->createMock(NewDay::class);
        $newDay->method('isNewDay')->willReturn(true);
        $newDay->expects($this->once())->method('render')
            ->with($stage, $this->isInstanceOf(Action::class), $village)
            ->willReturnCallback(static function (Stage $stage): void {
                $stage->scene = null;
                $stage->title = 'Choose Your Party Alignment';
            });

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('flush');
        $loop = $this->loop($renderer, $newDay, $entityManager);

        $this->assertSame('Choose Your Party Alignment', $loop->getStage($character)->title);
        $this->assertSame($stage, $loop->getStage($character));
    }

    public function testAnExistingCampaignIsNotInterruptedOnLoad(): void
    {
        $character = new Character(properties: [NewDay::LastNewDayProperty => 1]);
        $village = new Scene();
        $village->setProperty('lots.location', 'village');
        $character->stage = new Stage(owner: $character, scene: $village);
        $newDay = $this->createMock(NewDay::class);
        $newDay->expects($this->never())->method('render');

        $loop = $this->loop($this->createStub(SceneRenderer::class), $newDay, $this->createStub(EntityManagerInterface::class));

        $this->assertSame($character->stage, $loop->getStage($character));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnExistingPatronRoomClosesBeforeHandlingAnUnverifiedStage(bool $action): void
    {
        $character = new Character();
        $inn = new Scene(title: 'Chester’s');
        $inn->setProperty('lots.location', 'inn');
        $character->stage = $stage = new Stage(owner: $character, scene: $inn, title: 'Patreon Back Room');
        $stage->setProperty(PatronRoomAccess::INSIDE, true);
        $renderer = $this->createMock(SceneRenderer::class);
        $renderer->expects(self::once())->method('render')->with($stage, $inn)->willReturnCallback(
            static function (Stage $stage, Scene $scene): Stage {
                $stage->title = $scene->title;
                return $stage;
            },
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $em->method('getConnection')->willReturn($connection);
        $loop = $this->loop($renderer, $this->createStub(NewDay::class), $em);
        $result = $action ? $loop->takeAction($character, 'obsolete-action') : $loop->getStage($character);
        self::assertFalse(PatronRoomAccess::isInside($result));
        self::assertSame('Chester’s', $result->title);
    }

    public function testExpiredSceneShowsNewDayFirstAndOnlyGrantsItOnce(): void
    {
        $character = new Character(properties: [NewDay::LastNewDayProperty => time() - NewDay::DEFAULT_SECONDS - 100]);
        $scene = new Scene(title: 'The Political Wilderness');
        $scene->setProperty('lots.location', 'forest');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 9);
        $character->stage = $stage = new Stage(owner: $character, scene: $scene, title: 'The Political Wilderness');
        $actions = new ActionService();
        $actions->resetActionGroups($stage);
        $old = new Action(scene: $scene, title: 'Look for a fight');
        $stage->addAction(ActionGroup::EMPTY, $old);
        $stage->addParagraph(new Paragraph(id: 'old', text: 'Old scene'));

        $dispatch = new EventDispatcher();
        $rollovers = 0;
        $dispatch->addListener(NewDay::OnNewDayAfter, static function () use (&$rollovers): void { ++$rollovers; });
        $newDay = new NewDay(new NullLogger(), $actions, $dispatch);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $em->method('getConnection')->willReturn($db);
        $loop = $this->loop($this->createStub(SceneRenderer::class), $newDay, $em);

        $this->assertSame('It is a new day!', $loop->getStage($character)->title);
        $this->assertNull($stage->scene);
        $this->assertArrayNotHasKey('old', $stage->paragraphs);
        $continue = array_values($stage->actionGroups[ActionGroup::EMPTY]->getActions());
        $this->assertCount(1, $continue);
        $this->assertSame('Continue', $continue[0]->title);
        $this->assertSame(9, $continue[0]->sceneId);
        $this->assertSame($stage, $loop->takeAction($character, $old->id));
        $this->assertSame($stage, $loop->getStage($character));
        $this->assertSame(1, $rollovers);
    }

    public function testAnActionCrossingRolloverDoesNotPlayTheOldAction(): void
    {
        $character = new Character(properties: [NewDay::LastNewDayProperty => time() - NewDay::DEFAULT_SECONDS - 100]);
        $scene = new Scene(title: "Chester's");
        $scene->setProperty('lots.location', 'inn');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 7);
        $character->stage = new Stage(owner: $character, scene: $scene);
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $loop = $this->loop($this->createStub(SceneRenderer::class),
            new NewDay(new NullLogger(), new ActionService(), new EventDispatcher()), $em);

        self::assertSame('It is a new day!', $loop->takeAction($character, 'stale-purchase')->title);
        $next = array_values($character->stage->actionGroups[ActionGroup::EMPTY]->getActions())[0];
        self::assertSame([], $next->parameters);
        self::assertSame(7, $next->sceneId);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExpiredBattleGivesWayToNewDayBeforeAnyOldAction(bool $submitOldAction): void
    {
        $character = new Character(properties: [NewDay::LastNewDayProperty => time() - NewDay::DEFAULT_SECONDS - 100]);
        $scene = new Scene(title: 'The Political Wilderness');
        $scene->setProperty('lots.location', 'forest');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 9);
        $battle = $this->createStub(BattleState::class);
        $battle->method('isOver')->willReturn(false);
        $character->stage = $stage = new Stage(owner: $character, scene: $scene, title: 'In battle');
        $stage->addAttachment(new Attachment(), [], ['battleState' => $battle]);
        $stage->addParagraph(new Paragraph(id: 'battle', text: 'The old opponent attacks.'));
        $actions = new ActionService();
        $actions->resetActionGroups($stage);
        $attack = new Action(scene: $scene, title: 'Attack', parameters: ['op' => 'fight']);
        $stage->addAction(ActionGroup::EMPTY, $attack);

        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::once())->method('flush');
        $dispatch = new EventDispatcher();
        $rollovers = 0;
        $dispatch->addListener(NewDay::OnNewDayAfter, static function () use (&$rollovers): void { ++$rollovers; });
        $loop = $this->loop($this->createStub(SceneRenderer::class), new NewDay(new NullLogger(), $actions, $dispatch), $em);

        $result = $submitOldAction ? $loop->takeAction($character, $attack->id) : $loop->getStage($character);
        self::assertSame('It is a new day!', $result->title);
        self::assertSame([], $result->attachments);
        self::assertArrayNotHasKey('battle', $result->paragraphs);
        $continue = array_values($result->actionGroups[ActionGroup::EMPTY]->getActions());
        self::assertCount(1, $continue);
        self::assertSame('Continue', $continue[0]->title);
        self::assertSame(9, $continue[0]->sceneId);
        self::assertSame([], $continue[0]->parameters);
        self::assertSame($result, $loop->getStage($character));
        self::assertSame(1, $rollovers);
    }

    public function testBattleWithinTheSameDayIsPreserved(): void
    {
        $character = new Character(properties: [NewDay::LastNewDayProperty => time()]);
        $scene = new Scene(title: 'The Political Wilderness');
        $scene->setProperty('lots.location', 'forest');
        $battle = $this->createStub(BattleState::class);
        $battle->method('isOver')->willReturn(false);
        $character->stage = $stage = new Stage(owner: $character, scene: $scene);
        $stage->addAttachment(new Attachment(), [], ['battleState' => $battle]);
        $newDay = new NewDay(new NullLogger(), new ActionService(), new EventDispatcher());
        $loop = $this->loop($this->createStub(SceneRenderer::class), $newDay, $this->createStub(EntityManagerInterface::class));

        self::assertSame($scene, $loop->getStage($character)->scene);
        self::assertSame($battle, $stage->attachments[0]['data']['battleState']);
    }

    #[TestWith(['2027-01-15T06:00:00Z'])]
    #[TestWith(['2027-07-15T06:00:00Z'])]
    public function testNewsDayStartsAtOneAlbertaMidnightForAllCharacters(string $midnightUtc): void
    {
        $midnight = strtotime($midnightUtc);
        $now = $midnight - 1;
        $live = $this->fixedNewDay($now);
        $early = new Character(properties: [NewDay::LastNewDayProperty => $midnight - 72000]);
        $late = new Character(properties: [NewDay::LastNewDayProperty => $now]);

        self::assertFalse($live->isNewDay($early));
        self::assertFalse($live->isNewDay($late));
        $now = $midnight;
        self::assertTrue($live->isNewDay($early));
        self::assertTrue($live->isNewDay($late));
        self::assertTrue($live->isNewDay(new Character()));

        $live->setLastNewDay($late);
        self::assertFalse($live->isNewDay($late));
        $now += 3600;
        self::assertFalse($live->isNewDay($late));
    }

    public function testShortCyclesUseSharedBoundariesToo(): void
    {
        $now = strtotime('2027-01-15T06:29:59Z');
        $quick = $this->fixedNewDay($now, seconds: 1800);
        $character = new Character(properties: [NewDay::LastNewDayProperty => $now - 10]);

        self::assertFalse($quick->isNewDay($character));
        ++$now;
        self::assertTrue($quick->isNewDay($character));
    }

    #[TestWith([1, false, 15])]
    #[TestWith([86400, false, 15])]
    #[TestWith([86401, false, 20])]
    #[TestWith([86400 * 7, false, 20])]
    #[TestWith([86401, true, 15])]
    #[TestWith([null, false, 15])]
    public function testReturningPlayerBonusUsesPreviousNewsCycleAndActualPresence(?int $secondsSinceLastDay, bool $visitedYesterday, int $expected): void
    {
        $now = strtotime('2027-07-15T06:00:00Z');
        $character = new Character(properties: [
            NewDay::LastNewDayProperty => $secondsSinceLastDay === null ? null : $now - $secondsSinceLastDay,
            HealthHandler::Turns => 4,
        ]);
        (new \ReflectionProperty(Character::class, 'id'))->setValue($character, 23);
        $scene = new Scene(title: 'Political Wilderness');
        $scene->setProperty('lots.location', 'forest');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 9);
        $character->stage = $stage = new Stage(owner: $character, scene: $scene);
        $db = $this->createMock(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->expects($secondsSinceLastDay !== null && $secondsSinceLastDay > 86400 ? self::once() : self::never())
            ->method('fetchOne')->with(self::stringContains('previous_active'), [23, $now - 86400, $now, $now - 86400, $now])
            ->willReturn($visitedYesterday ? 1 : false);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::exactly(2))->method('flush');
        $health = new HealthHandler($this->createStub(GameStateService::class), null);
        $dispatch = new EventDispatcher();
        $dispatch->addListener(NewDay::OnNewDayAfter, $health->onNewDayEvent(...));
        $newDay = $this->fixedNewDay($now, $dispatch, presence: new PlayerPresence($db));
        $loop = $this->loop($this->createStub(SceneRenderer::class), $newDay, $em);

        self::assertSame('It is a new day!', $loop->getStage($character)->title);
        self::assertSame($expected, $health->getTurns($character));
        self::assertSame($expected === 20, isset($stage->paragraphs['lots.newDay.personalTime']));
        if ($expected === 20) {
            self::assertSame(5, $stage->paragraphs['lots.newDay.personalTime']->context['bonus']);
            self::assertStringContainsString('You took some personal time yesterday', $stage->paragraphs['lots.newDay.personalTime']->text);
        }
        self::assertSame(HealthHandler::ExileTurnLimit, $health->getExileTurns($character));
        self::assertSame($now, $character->getProperty(NewDay::LastNewDayProperty));
        // Reopening on web or Discord cannot grant a second bonus.
        self::assertSame($stage, $loop->getStage($character));
        self::assertSame($expected, $health->getTurns($character));

        // A return bonus expires with the news cycle; it does not carry over.
        $now += 86400;
        $stage->scene = $scene;
        self::assertSame('It is a new day!', $loop->getStage($character)->title);
        self::assertSame(15, $health->getTurns($character));
        self::assertArrayNotHasKey('lots.newDay.personalTime', $stage->paragraphs);
    }

    public function testExhaustedPurgatoryRevivesOnceAtAlbertaMidnightAndContinuesToTown(): void
    {
        $now = strtotime('2027-07-15T05:59:59Z');
        $character = new Character(properties: [
            NewDay::LastNewDayProperty => $now - 1,
            HealthHandler::HealthPropertyName => 0,
            HealthHandler::Turns => 0,
        ]);
        $health = new HealthHandler($this->createStub(GameStateService::class), null);
        for ($i = 0; $i < HealthHandler::ExileTurnLimit; ++$i) {
            $health->spendExileTurn($character);
        }

        $town = new Scene(title: 'Public Square');
        $town->setProperty('lots.location', 'village');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($town, 5);
        $exile = new Scene(title: 'Political Purgatory');
        $exile->setProperty('lots.location', 'graveyard');
        $character->stage = $stage = new Stage(owner: $character, scene: $exile, title: 'Political Purgatory');
        $dispatch = new EventDispatcher();
        $dispatch->addListener(NewDay::OnNewDayAfter, $health->onNewDayEvent(...));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->exactly(2))->method('flush');
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $em->method('getConnection')->willReturn($db);
        $sceneRepository = $this->createStub(SceneRepository::class);
        $sceneRepository->method('getDefaultScene')->willReturn($town);
        $sceneRepository->method('find')->willReturnCallback(static fn ($id): ?Scene => $id === $town->id ? $town : null);
        $renderer = $this->createMock(SceneRenderer::class);
        $renderer->expects($this->once())->method('render')->with($stage, $town)
            ->willReturnCallback(static function (Stage $stage, Scene $scene): Stage {
                $stage->scene = $scene;
                $stage->title = $scene->title;
                return $stage;
            });
        $loop = $this->loop($renderer, $this->fixedNewDay($now, $dispatch), $em,
            scenes: $sceneRepository, actionService: new ActionService());

        self::assertSame($exile, $loop->getStage($character)->scene);
        self::assertFalse($health->isAlive($character));
        self::assertSame(0, $health->getExileTurns($character));
        self::assertSame(0, $health->getTurns($character));

        ++$now;
        self::assertSame('It is a new day!', $loop->getStage($character)->title);
        self::assertSame($health->getMaxHealth($character), $health->getHealth($character));
        self::assertSame(HealthHandler::DefaultWildernessTurns, $health->getTurns($character));
        self::assertSame(HealthHandler::ExileTurnLimit, $health->getExileTurns($character));
        self::assertSame($now, $character->getProperty(NewDay::LastNewDayProperty));
        self::assertSame(1, $health->getResurrections($character));
        self::assertSame(1, $stage->paragraphs['lotgd.paragraph.Health.newDay.resurrection']->context['resurrections']);
        $continue = array_values($stage->actionGroups[ActionGroup::EMPTY]->getActions());
        self::assertCount(1, $continue);
        self::assertSame('Continue', $continue[0]->title);
        self::assertSame($town->id, $continue[0]->sceneId);
        self::assertSame($stage, $loop->getStage($character));
        self::assertSame($town, $loop->takeAction($character, $continue[0]->id)->scene);
        self::assertSame(1, $health->getAge($character));
    }

    private function fixedNewDay(int &$now, ?EventDispatcher $dispatcher = null, int $seconds = NewDay::DEFAULT_SECONDS, ?PlayerPresence $presence = null): NewDay
    {
        return new class($now, $dispatcher ?? new EventDispatcher(), $seconds, $presence) extends NewDay {
            private int $clock;

            public function __construct(int &$now, EventDispatcher $dispatcher, int $seconds, ?PlayerPresence $presence)
            {
                parent::__construct(new NullLogger(), new ActionService(), $dispatcher, $seconds, $presence);
                $this->clock =& $now;
            }

            protected function now(): int
            {
                return $this->clock;
            }
        };
    }

    public function testSavedPurgatoryNoticeNoLongerMentionsTurns(): void
    {
        $character = new Character();
        $scene = new Scene(title: 'Political Purgatory');
        $scene->setProperty('lots.location', 'graveyard');
        $character->stage = $stage = new Stage(owner: $character, scene: $scene);
        $id = 'lotgd2.paragraph.fightTemplate.tooTired';
        $stage->addParagraph(new Paragraph(id: $id, text: 'You are out of relevance or exile turns.'));
        $loop = $this->loop($this->createStub(SceneRenderer::class),
            $this->createStub(NewDay::class), $this->createStub(EntityManagerInterface::class));
        self::assertStringNotContainsString('exile turns', $loop->getStage($character)->paragraphs[$id]->text);
        self::assertStringContainsString('relevance', $stage->paragraphs[$id]->text);
    }

    public function testIncomingChallengeBlocksStageLoadAndStaleGameActions(): void
    {
        $character = new Character();
        (new \ReflectionProperty(Character::class, 'id'))->setValue($character, 4);
        $character->stage = new Stage(owner: $character, title: 'Saved bank screen');
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $ticket = ['challenger_id' => 8, 'challenge_until' => time() + 60];
        $attacker = ['name' => 'Rival', 'properties' => null];
        $db->method('fetchAssociative')->willReturnOnConsecutiveCalls($ticket, $attacker, $ticket, $attacker);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::never())->method('flush');
        $newDay = $this->createMock(NewDay::class);
        $newDay->expects(self::never())->method('isNewDay');
        $loop = $this->loop($this->createStub(SceneRenderer::class), $newDay, $em, new PvpChallengeLock($db));

        self::assertTrue($loop->getStage($character)->getProperty(PvpChallengeLock::WAITING));
        self::assertTrue($loop->takeAction($character, 'previous-bank-action')->getProperty(PvpChallengeLock::WAITING));
        self::assertSame('Saved bank screen', $character->stage->title);
    }

    #[TestWith(['fields', false])]
    #[TestWith(['room', false])]
    #[TestWith(['fields', true])]
    public function testSelectingSleepingCharacterWakesImmediately(string $shelter, bool $newCycle): void
    {
        $character = new Character(properties: [
            NewDay::LastNewDayProperty => time() - ($newCycle ? 2 * NewDay::DEFAULT_SECONDS : 0),
        ]);
        (new \ReflectionProperty(Character::class, 'id'))->setValue($character, 4);
        $scene = new Scene(title: $shelter === 'room' ? 'Chester’s' : 'The Public Square',
            templateClass: $shelter === 'room' ? \LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate::class : null);
        $scene->setProperty('lots.location', $shelter === 'room' ? 'inn' : 'village');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 9);
        $character->stage = $stage = new Stage(owner: $character, scene: $scene, title: 'Asleep');
        $stage->setProperty('lots.sleeping', $shelter);
        $actions = new ActionService();
        $actions->resetActionGroups($stage);
        $stage->addAction(ActionGroup::EMPTY, new Action($scene, 'Wake up', ['lots.rest' => 'wake']));
        $db = $this->createMock(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->expects(self::once())->method('fetchAssociative')->willReturn(['raided' => 0, 'raid_loss' => 0]);
        $db->expects(self::once())->method('delete')->with('campaign_sleep', ['character_id' => 4]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $em->expects(self::once())->method('flush');
        $renderer = $this->createMock(SceneRenderer::class);
        $renderer->expects(!$newCycle && $shelter === 'room' ? self::once() : self::never())->method('renderOnSceneChange');
        $renderer->expects($newCycle ? self::never() : self::once())->method('render')
            ->willReturnCallback(static function (Stage $stage, Scene $scene) use ($actions): Stage {
                $stage->title = $scene->title;
                $stage->setProperty("lots.innVersion", \LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate::VERSION);
                $stage->clear();
                $actions->resetActionGroups($stage);
                return $stage;
            });
        $rest = new CampaignRest(
            $db, $this->createStub(HealthHandler::class),
            $this->createStub(\LotGD2\Game\Handler\StatsHandler::class),
            $this->createStub(\LotGD2\Game\Random\DiceBagInterface::class),
            $actions, $this->createStub(\LotGD2\Game\Handler\WealthHandler::class),
            $this->createStub(\LotGD2\Repository\CharacterRepository::class),
            new \LotGD2\Game\Rest\PvpOutcome($em, $this->createStub(\LotGD2\Game\Handler\WealthHandler::class),
                $this->createStub(\LotGD2\Game\Handler\StatsHandler::class),
                new \LotGD2\Game\Social\CharacterMail($db), $this->createStub(SceneRepository::class)),
        );
        $newDay = new NewDay(new NullLogger(), $actions, new EventDispatcher());
        $loop = $this->loop($renderer, $newDay, $em, actionService: $actions, rest: $rest);
        $result = $loop->getStage($character);
        self::assertFalse($rest->isSleeping($result));
        self::assertSame('You wake up undisturbed.', $result->paragraphs['lots.rest.message']->text);
        self::assertSame($newCycle ? 'It is a new day!' : $scene->title, $result->title);
        self::assertSame($result, $loop->getStage($character));
    }

    private function loop(SceneRenderer $renderer, NewDay $newDay, EntityManagerInterface $manager, ?PvpChallengeLock $lock = null, ?SceneRepository $scenes = null, ?ActionService $actionService = null, ?CampaignRest $rest = null): GameLoop
    {
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('getContainer')->willReturn($this->createStub(ContainerInterface::class));

        return new GameLoop(
            $kernel,
            new Stopwatch(),
            $manager,
            new NullLogger(),
            $this->createStub(EventDispatcherInterface::class),
            $renderer,
            $scenes ?? $this->createStub(SceneRepository::class),
            $actionService ?? $this->createStub(ActionService::class),
            $newDay,
            $rest ?? $this->createStub(CampaignRest::class),
            challengeLock: $lock,
        );
    }
}

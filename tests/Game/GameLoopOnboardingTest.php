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
use LotGD2\Game\GameTime\NewDay;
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

    public function testNewsDayDefaultAndShortTestOverride(): void
    {
        $now = time();
        $live = new NewDay(new NullLogger(), new ActionService(), new EventDispatcher());
        $quick = new NewDay(new NullLogger(), new ActionService(), new EventDispatcher(), 1800);
        $character = new Character(properties: [NewDay::LastNewDayProperty => $now - 1900]);
        self::assertFalse($live->isNewDay($character));
        self::assertTrue($quick->isNewDay($character));
        $character->setProperty(NewDay::LastNewDayProperty, $now - NewDay::DEFAULT_SECONDS - 100);
        self::assertTrue($live->isNewDay($character));
        $character->setProperty(NewDay::LastNewDayProperty, null);
        self::assertTrue($live->isNewDay($character));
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

    private function loop(SceneRenderer $renderer, NewDay $newDay, EntityManagerInterface $manager, ?PvpChallengeLock $lock = null): GameLoop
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
            $this->createStub(SceneRepository::class),
            $this->createStub(ActionService::class),
            $newDay,
            $this->createStub(CampaignRest::class),
            challengeLock: $lock,
        );
    }
}

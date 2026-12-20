<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Rest;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Stage\ActionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CampaignRest::class)]
final class CampaignRestTest extends TestCase
{
    public function testConfirmationThenSleepAndWakeWithoutRefillingTurns(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('insert')->with('campaign_sleep',
            self::callback(static fn (array $row) => $row['shelter'] === 'fields' && $row['character_id'] === 4));
        $db->expects(self::once())->method('fetchOne')->willReturn(6);
        $db->expects(self::once())->method('delete')->with('campaign_sleep', ['character_id' => 4]);
        $rest = $this->service($db);
        $stage = $this->stage('village');
        $stage->owner->setProperty(HealthHandler::HealthPropertyName, 4);
        self::assertTrue($rest->addActions($stage));
        self::assertFalse($rest->addActions($stage));
        self::assertContains('Sleep in the fields', $this->labels($stage));
        $this->runAction($rest, $stage, $this->action($stage, 'Sleep in the fields'));
        $this->runAction($rest, $stage, $this->action($stage, 'Go to sleep'));
        self::assertTrue($rest->isSleeping($stage));
        self::assertSame('Asleep in the Fields', $stage->title);
        self::assertSame(['Wake up'], $this->labels($stage));
        $this->runAction($rest, $stage, $this->action($stage, 'Wake up'));
        self::assertFalse($rest->isSleeping($stage));
        self::assertStringContainsString('lost 3 credibility', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame(1, $stage->owner->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
    }

    public function testRoomRequiresPaymentBeforeSleepAndRechecksAtConfirmation(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('insert');
        $rest = $this->service($db);
        $stage = $this->stage('inn');
        $rest->addActions($stage);
        self::assertNotContains('Sleep in your room', $this->labels($stage));
        self::assertContains('Break into a room', $this->labels($stage));
        $stage->owner->setProperty('lots.roomDay', 101);
        $stage->setProperty('lots.restMenu', false);
        $rest->addActions($stage);
        $this->runAction($rest, $stage, $this->action($stage, 'Sleep in your room'));
        $stage->owner->setProperty(NewDay::LastNewDayProperty, 102);
        $this->runAction($rest, $stage, $this->action($stage, 'Go to sleep'));
        self::assertFalse($rest->isSleeping($stage));
        self::assertStringContainsString('need a room', $stage->paragraphs['lots.rest.message']->text);
    }

    public function testRoomChallengeRevalidatesAndRecordsOnlyOneResult(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')->willReturn([['character_id' => 12, 'name' => 'Rival', 'level' => 4]]);
        $db->expects(self::once())->method('fetchAssociative')->with(self::stringContains('FOR UPDATE'), [12])->willReturn([
            'account_id' => 7, 'level' => 4, 'shelter' => 'room', 'started_at' => time(), 'raided' => 0,
        ]);
        $db->expects(self::once())->method('update')->with('campaign_sleep', ['raided' => 1, 'raid_loss' => 6], ['character_id' => 12]);
        $dice = $this->createMock(DiceBagInterface::class);
        $dice->expects(self::once())->method('chance')->with(30)->willReturn(true);
        $rest = $this->service($db, $dice);
        $stage = $this->stage('inn');
        $rest->addActions($stage);
        $this->runAction($rest, $stage, $this->action($stage, 'Break into a room'));
        $raid = $this->action($stage, 'Challenge Rival (Lv 4)');
        $this->runAction($rest, $stage, $raid);
        self::assertStringContainsString('earned 20 experience', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame(7, $stage->owner->getProperty(HealthHandler::Turns));
        $this->runAction($rest, $stage, $raid);
        self::assertSame(7, $stage->owner->getProperty(HealthHandler::Turns));
    }

    public function testStaleOrSameAccountTargetDoesNotCostATurn(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAssociative')->willReturn([
            'account_id' => 5, 'level' => 4, 'shelter' => 'fields', 'started_at' => time(), 'raided' => 0,
        ]);
        $db->expects(self::never())->method('update');
        $rest = $this->service($db);
        $stage = $this->stage('village');
        $this->runAction($rest, $stage, new Action($stage->scene,
            parameters: ['lots.rest' => 'raid-fields', 'lots.restTarget' => 12]));
        self::assertStringContainsString('No turn spent', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
    }

    private function service(Connection $db, ?DiceBagInterface $dice = null): CampaignRest
    {
        return new CampaignRest($db, new HealthHandler($this->createStub(GameStateService::class), null),
            new StatsHandler(null, $this->createStub(EquipmentHandler::class)),
            $dice ?? $this->createStub(DiceBagInterface::class), new ActionService());
    }

    private function stage(string $place): Stage
    {
        $scene = new Scene(title: 'Here');
        $scene->setProperty('lots.location', $place);
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($scene, 1);
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 5);
        $character = new Character(name: 'Player', level: 4, properties: [
            NewDay::LastNewDayProperty => 101, HealthHandler::Turns => 8,
        ]);
        (new \ReflectionProperty(Character::class, 'id'))->setValue($character, 4);
        $character->account = $user;
        $stage = new Stage(owner: $character, scene: $scene);
        (new ActionService())->resetActionGroups($stage);
        return $stage;
    }

    private function runAction(CampaignRest $rest, Stage $stage, Action $action): void
    {
        $notice = $rest->handle($stage, $action);
        $stage->clear();
        (new ActionService())->resetActionGroups($stage);
        $stage->setProperty('lots.restMenu', false);
        $rest->present($stage, $action, $notice);
    }

    private function action(Stage $stage, string $label): Action
    {
        return array_find($stage->actionGroups[ActionGroup::EMPTY]->getActions(),
            static fn (Action $action): bool => $action->title === $label);
    }

    private function labels(Stage $stage): array
    {
        return array_values(array_map(static fn (Action $action): ?string => $action->title,
            $stage->actionGroups[ActionGroup::EMPTY]->getActions()));
    }
}

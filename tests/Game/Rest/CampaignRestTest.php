<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Rest;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Rest\PvpOutcome;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Repository\SceneRepository;
use LotGD2\Game\Stage\ActionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CampaignRest::class)]
final class CampaignRestTest extends TestCase
{
    public function testOneActionSleepsAndWakingDoesNotRefillTurns(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('insert')->with('campaign_sleep',
            self::callback(static fn (array $row) => $row['shelter'] === 'fields' && $row['character_id'] === 4));
        $db->expects(self::once())->method('fetchAssociative')->willReturn(['raided' => 1, 'raid_loss' => 6]);
        $db->expects(self::once())->method('delete')->with('campaign_sleep', ['character_id' => 4]);
        $rest = $this->service($db);
        $stage = $this->stage('village');
        $stage->owner->setProperty(HealthHandler::HealthPropertyName, 4);
        self::assertTrue($rest->addActions($stage));
        self::assertFalse($rest->addActions($stage));
        self::assertContains('Sleep in the fields', $this->labels($stage));
        $this->runAction($rest, $stage, $this->action($stage, 'Sleep in the fields'));

        self::assertTrue($rest->isSleeping($stage));
        self::assertSame('Asleep in the Fields', $stage->title);
        self::assertSame('You turn in under the open sky. If a rival defeats you, you lose experience and any money on hand.', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame(['Wake up'], $this->labels($stage));
        $this->runAction($rest, $stage, $this->action($stage, 'Wake up'));
        self::assertFalse($rest->isSleeping($stage));
        self::assertStringContainsString('lost 3 credibility', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame(1, $stage->owner->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
    }

    public function testOldSavedConfirmationButtonsAreReplacedNotDuplicated(): void
    {
        $rest = $this->service($this->createStub(Connection::class));
        $stage = $this->stage('village');
        $stage->setProperty('lots.restMenu', 2);
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, 'Sleep in the fields', ['lots.rest' => 'confirm-fields']));
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, 'Go to sleep', ['lots.rest' => 'sleep-fields']));
        $rest->addActions($stage);
        self::assertSame(['Look for sleepers in the fields', 'Sleep in the fields'], $this->labels($stage));
        self::assertSame('lots.rest.sleep', $this->action($stage, 'Sleep in the fields')->reference);
    }

    public function testPublicSquarePlacesFieldSearchAfterWildernessInNewAndSavedMenus(): void
    {
        $rest = $this->service($this->createStub(Connection::class));
        foreach ([false, true] as $saved) {
            $stage = $this->stage('village');
            $outing = new ActionGroup('out', 'Out and About', actions: [
                new Action(title: 'The Political Wilderness', reference: 'lots.location.forest'),
                new Action(title: 'The Morning Briefing', reference: 'lots.location.news'),
            ]);
            $stage->addActionGroup($outing);
            $old = new Action($stage->scene, 'Look for sleepers in the fields', ['lots.rest' => 'list-fields']);
            if ($saved) {
                $stage->setProperty('lots.restMenu', 3);
                $stage->addAction(ActionGroup::EMPTY, $old);
                $stage->addActionGroup(new ActionGroup('lots.rest.quick', actions: [
                    new Action(title: 'Sleep in the fields', reference: 'lots.rest.sleep'),
                ]));
            }
            $sleepBefore = $stage->actionGroups['lots.rest.quick'] ?? null;
            self::assertTrue($rest->addActions($stage));
            self::assertFalse($rest->addActions($stage));
            self::assertSame(['lots.location.forest', 'lots.rest.list-fields', 'lots.location.news'],
                array_values(array_column($outing->getActions(), 'reference')));
            self::assertSame([], $stage->actionGroups[ActionGroup::EMPTY]->getActions());
            self::assertSame('Sleep in the fields', $this->action($stage, 'Sleep in the fields')->title);
            if ($saved) {
                self::assertSame($sleepBefore, $stage->actionGroups['lots.rest.quick']);
                self::assertSame($old->id, $outing->getActionByReference('lots.rest.list-fields')->id);
            }
        }
    }

    public function testInnRestActionsAreHiddenWhileTalkingShop(): void
    {
        $rest = $this->service($this->createStub(Connection::class));
        $stage = $this->stage('inn');
        $stage->owner->setProperty('lots.roomDay', 101);
        $stage->setProperty(PoliticalInnTemplate::TALK_SHOP, true);
        self::assertFalse($rest->addActions($stage));
        self::assertSame([], $this->labels($stage));

        $stage->setProperty(PoliticalInnTemplate::TALK_SHOP, false);
        $stage->setProperty(PoliticalInnTemplate::CHESTER_MENU, false);
        self::assertFalse($rest->addActions($stage));
        self::assertSame([], $this->labels($stage));
        $stage->setProperty(PoliticalInnTemplate::CHESTER_MENU, true);
        self::assertTrue($rest->addActions($stage));
        self::assertContains('Sleep in your room', $this->labels($stage));
    }

    public function testRoomRequiresPaymentAndRechecksOnSleep(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('insert');
        $rest = $this->service($db);
        $stage = $this->stage('inn');
        $rest->addActions($stage);
        self::assertNotContains('Sleep in your room', $this->labels($stage));
        self::assertContains('Ask Chester for the room keys', $this->labels($stage));
        $stage->owner->setProperty('lots.roomDay', 101);
        $stage->setProperty('lots.restMenu', false);
        $rest->addActions($stage);
        $sleep = $this->action($stage, 'Sleep in your room');
        $stage->owner->setProperty(NewDay::LastNewDayProperty, 102);
        $this->runAction($rest, $stage, $sleep);
        self::assertFalse($rest->isSleeping($stage));
        self::assertStringContainsString('need a room', $stage->paragraphs['lots.rest.message']->text);
    }

    public function testRivalMenusReplaceIntroAndListEveryEligibleTargetWithReturnLast(): void
    {
        foreach (['village' => 'fields', 'inn' => 'room'] as $location => $place) {
            foreach ([0, 12] as $count) {
                $targets = [];
                $expected = [];
                for ($i = 1; $i <= $count; ++$i) {
                    $targets[] = ['character_id' => 100 + $i, 'name' => 'Rival ' . $i, 'level' => 4];
                    $expected[] = 'Challenge Rival ' . $i . ' (Lv 4)';
                }
                $db = $this->createMock(Connection::class);
                $db->expects(self::once())->method('fetchAllAssociative')->with(
                    self::callback(static fn(string $sql) => !str_contains($sql, 'LIMIT'))
                )->willReturn($targets);
                $wealth = new WealthHandler($this->createStub(GameStateService::class), null);
                $rest = $this->service($db, wealth: $wealth);
                $stage = $this->stage($location);
                $wealth->setGold($stage->owner, 1000);
                $stage->addParagraph(new Paragraph(Stage::SceneText, 'Entrance description'));
                $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, 'Unrelated town action'));
                $rest->present($stage, new Action($stage->scene, parameters: ['lots.rest' => 'list-' . $place]), null);
                self::assertSame($place === 'room' ? 'Chester’s Room Keys' : 'Sleeping Rivals', $stage->title);
                self::assertArrayNotHasKey(Stage::SceneText, $stage->paragraphs);
                $expected[] = $place === 'room' ? 'Return to Chester' : 'Return to the Public Square';
                self::assertSame($expected, $this->labels($stage));
                self::assertStringContainsString($count === 0 ? 'No eligible rivals' : 'Choose a rival', $stage->paragraphs['lots.rest.message']->text);
                self::assertFalse($rest->addActions($stage));
                self::assertFalse(PlayerPresence::availableAt($stage));
                self::assertSame($expected, $this->labels($stage));
                self::assertNull($stage->owner->getProperty('lots.restAttacksUsed'));
                self::assertSame(1000, $wealth->getGold($stage->owner));
            }
        }
    }

    public function testOfflineDefenderStartsAtLeastFullWithoutChangingPersistentHealth(): void
    {
        foreach (['village' => 'fields', 'inn' => 'room'] as $location => $place) {
            foreach ([3, 45] as $hp) {
                $db = $this->createMock(Connection::class);
                $db->expects(self::once())->method('fetchAssociative')->willReturn([
                    'account_id' => 7, 'level' => 4, 'shelter' => $place, 'started_at' => time(), 'raided' => 0,
                ]);
                $rivals = $this->createStub(CharacterRepository::class);
                $defender = new Character(level: 4, properties: [HealthHandler::HealthPropertyName => $hp]);
                $rivals->method('find')->willReturn($defender);
                $stage = $this->stage($location);
                $stage->owner->setProperty(HealthHandler::HealthPropertyName, 18);
                $wealth = new WealthHandler($this->createStub(GameStateService::class), null);
                $wealth->setGold($stage->owner, 1000);
                $rest = $this->service($db, wealth: $wealth, rivals: $rivals);
                $this->runAction($rest, $stage, new Action($stage->scene,
                    parameters: ['lots.rest' => 'raid-' . $place, 'lots.restTarget' => 12]));
                self::assertTrue($rest->isDueling($stage));
                self::assertSame(max($hp, 40), $stage->getProperty('lots.restDuel')['hp']);
                self::assertSame(40, $stage->getProperty('lots.restDuel')['max']);
                self::assertSame($hp, $defender->getProperty(HealthHandler::HealthPropertyName));
                self::assertSame(18, $stage->owner->getProperty(HealthHandler::HealthPropertyName));
            }
        }
    }

    public function testRoomChallengeCostsFourRoomsAndUsesASeparateFight(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')->willReturn([['character_id' => 12, 'name' => 'Rival', 'level' => 4]]);
        $db->expects(self::exactly(2))->method('fetchAssociative')->with(self::stringContains('FOR UPDATE'), [12])->willReturn([
            'account_id' => 7, 'level' => 4, 'shelter' => 'room', 'started_at' => time(), 'raided' => 0,
        ]);
        $db->expects(self::once())->method('update')->with('campaign_sleep', ['raided' => 1, 'raid_loss' => 0], ['character_id' => 12]);
        $db->expects(self::once())->method('insert')->with('lots_mail', self::callback(
            static fn (array $row): bool => $row['recipient_id'] === 12 && str_contains($row['body'], '40 experience and 37 Money'),
        ));
        $dice = $this->createMock(DiceBagInterface::class);
        $dice->expects(self::once())->method('throw')->with(6)->willReturn(6);
        $rivals = $this->createStub(CharacterRepository::class);
        $defender = new Character(name: 'Rival', level: 4, properties: [
            HealthHandler::HealthPropertyName => 3, HealthHandler::Turns => 6,
            StatsHandler::ExperiencePropertyName => 800, WealthHandler::GoldPropertyName => 37,
            'bank' => ['defaults' => 921],
        ]);
        $rivals->method('find')->willReturn($defender);
        $wealth = new WealthHandler($this->createStub(GameStateService::class), null);
        $rest = $this->service($db, $dice, $wealth, $rivals);
        $stage = $this->stage('inn');
        $stage->owner->level = 5;
        $stage->owner->setProperty(StatsHandler::AttackPropertyName, 100);
        $bribe = 4 * PoliticalInnTemplate::roomPrice(5);
        $wealth->setGold($stage->owner, $bribe + 9);
        $rest->addActions($stage);
        $this->runAction($rest, $stage, $this->action($stage, 'Ask Chester for the room keys'));
        $raid = $this->action($stage, 'Challenge Rival (Lv 4)');
        $this->runAction($rest, $stage, $raid);
        self::assertTrue($rest->isDueling($stage));
        self::assertSame(9, $wealth->getGold($stage->owner));
        self::assertSame(['Attack', 'Withdraw'], $this->labels($stage));
        self::assertSame('lotgd2.action.attack', $this->action($stage, 'Attack')->reference);
        self::assertSame('lotgd2.action.flee', $this->action($stage, 'Withdraw')->reference);
        $this->runAction($rest, $stage, $this->action($stage, 'Attack'));
        self::assertFalse($rest->isDueling($stage));
        self::assertStringContainsString('earned 72 experience', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame('Player Fight Result', $stage->title);
        self::assertSame(['Return to Chester'], $this->labels($stage));
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
        self::assertSame(46, $wealth->getGold($stage->owner));
        self::assertSame(0, $wealth->getGold($defender));
        self::assertSame(6, $defender->getProperty(HealthHandler::Turns));
        self::assertSame(3, $defender->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(760, $defender->getProperty(StatsHandler::ExperiencePropertyName));
        self::assertSame(['defaults' => 921], $defender->getProperty('bank'));
        self::assertSame(1, $stage->owner->getProperty('lots.restAttacksUsed'));
    }

    public function testRivalWhoWakesBeforeNextRoundCannotBeHit(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))->method('fetchAssociative')->willReturnOnConsecutiveCalls([
            'account_id' => 7, 'level' => 4, 'shelter' => 'fields', 'started_at' => time(), 'raided' => 0,
        ], false);
        $db->expects(self::never())->method('update');
        $rivals = $this->createStub(CharacterRepository::class);
        $rivals->method('find')->willReturn(new Character(name: 'Rival', level: 4));
        $stage = $this->stage('village');
        $rest = $this->service($db, rivals: $rivals);
        $this->runAction($rest, $stage, new Action($stage->scene,
            parameters: ['lots.rest' => 'raid-fields', 'lots.restTarget' => 12]));
        self::assertTrue($rest->isDueling($stage));
        $this->runAction($rest, $stage, $this->action($stage, 'Attack'));
        self::assertFalse($rest->isDueling($stage));
        self::assertStringContainsString('rival is gone', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame('Player Fight Result', $stage->title);
        self::assertSame(['Return to the Public Square'], $this->labels($stage));
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
    }

    public function testLosingAsTheChallengerSendsYouToPurgatory(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(3))->method('fetchAssociative')->willReturn([
            'account_id' => 7, 'level' => 4, 'shelter' => 'fields', 'started_at' => time(), 'raided' => 0,
        ]);
        $db->expects(self::never())->method('update');
        $dice = $this->createMock(DiceBagInterface::class);
        $dice->expects(self::exactly(4))->method('throw')->with(6)->willReturn(2);
        $rivals = $this->createStub(CharacterRepository::class);
        $defender = new Character(name: 'Rival', level: 4, properties: [
            HealthHandler::HealthPropertyName => 40, StatsHandler::AttackPropertyName => 8,
            StatsHandler::ExperiencePropertyName => 700,
        ]);
        $rivals->method('find')->willReturn($defender);
        $db->expects(self::once())->method('insert')->with('lots_mail', self::callback(
            static fn (array $row): bool => $row['recipient_id'] === 12 && str_contains($row['body'], '100 experience'),
        ));
        $stage = $this->stage('village');
        $stage->owner->setProperty(HealthHandler::HealthPropertyName, 15);
        $stage->owner->setProperty(StatsHandler::ExperiencePropertyName, 1000);
        $rest = $this->service($db, $dice, rivals: $rivals);
        $this->runAction($rest, $stage, new Action($stage->scene,
            parameters: ['lots.rest' => 'raid-fields', 'lots.restTarget' => 12]));
        $this->runAction($rest, $stage, $this->action($stage, 'Attack'));
        self::assertTrue($rest->isDueling($stage));
        self::assertSame(5, $stage->owner->getProperty(HealthHandler::HealthPropertyName));
        $this->runAction($rest, $stage, $this->action($stage, 'Attack'));
        self::assertFalse($rest->isDueling($stage));
        self::assertSame(0, $stage->owner->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(['Enter Political Purgatory'], $this->labels($stage));
        self::assertSame(850, $stage->owner->getProperty(StatsHandler::ExperiencePropertyName));
        self::assertSame(800, $defender->getProperty(StatsHandler::ExperiencePropertyName));
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
    }

    public function testThreeSeparatePlayerAttemptsCapAndResetWithoutUsingWildernessTurns(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(4))->method('fetchAssociative')->willReturn([
            'account_id' => 7, 'level' => 4, 'shelter' => 'fields', 'started_at' => time(), 'raided' => 0,
        ]);
        $rivals = $this->createStub(CharacterRepository::class);
        $rivals->method('find')->willReturn(new Character(name: 'Rival', level: 4));
        $stage = $this->stage('village');
        $stage->owner->setProperty(HealthHandler::Turns, 0);
        $rest = $this->service($db, rivals: $rivals);
        $raid = new Action($stage->scene, parameters: ['lots.rest' => 'raid-fields', 'lots.restTarget' => 12]);
        for ($i = 1; $i <= 3; ++$i) {
            $this->runAction($rest, $stage, $raid);
            self::assertTrue($rest->isDueling($stage));
            self::assertSame($i, $stage->owner->getProperty('lots.restAttacksUsed'));
            $this->runAction($rest, $stage, $this->action($stage, 'Withdraw'));
        }
        $this->runAction($rest, $stage, $raid);
        self::assertFalse($rest->isDueling($stage));
        self::assertStringContainsString('used all three', $stage->paragraphs['lots.rest.message']->text);
        $stage->owner->setProperty(NewDay::LastNewDayProperty, 102);
        $this->runAction($rest, $stage, $raid);
        self::assertTrue($rest->isDueling($stage));
        self::assertSame(1, $stage->owner->getProperty('lots.restAttacksUsed'));
        self::assertSame(0, $stage->owner->getProperty(HealthHandler::Turns));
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
        self::assertStringContainsString('No money or player fight spent', $stage->paragraphs['lots.rest.message']->text);
        self::assertSame(8, $stage->owner->getProperty(HealthHandler::Turns));
    }

    public function testLevelThreeCannotHuntOrStartChallengesInEitherLocation(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchAllAssociative');
        $db->expects(self::never())->method('fetchAssociative');
        $rest = $this->service($db);
        foreach (['village' => 'fields', 'inn' => 'room'] as $location => $place) {
            $stage = $this->stage($location);
            $stage->owner->level = 3;
            $this->runAction($rest, $stage, new Action($stage->scene, parameters: ['lots.rest' => 'list-' . $place]));
            self::assertStringContainsString('unlock at level 4', $stage->paragraphs['lots.rest.message']->text);
            $this->runAction($rest, $stage, new Action($stage->scene,
                parameters: ['lots.rest' => 'raid-' . $place, 'lots.restTarget' => 12]));
            self::assertFalse($rest->isDueling($stage));
            self::assertNull($stage->owner->getProperty('lots.restAttacksUsed'));
        }
    }

    public function testProtectedOrMoreThanOneLevelLowerTargetsCannotBeChallengedInEitherLocation(): void
    {
        foreach ([[4, 3], [6, 4]] as [$attackerLevel, $defenderLevel]) {
            foreach (['village' => 'fields', 'inn' => 'room'] as $location => $place) {
                $db = $this->createMock(Connection::class);
                $db->expects(self::once())->method('fetchAssociative')->willReturn([
                    'account_id' => 7, 'level' => $defenderLevel, 'shelter' => $place, 'started_at' => time(), 'raided' => 0,
                ]);
                $stage = $this->stage($location);
                $stage->owner->level = $attackerLevel;
                $wealth = new WealthHandler($this->createStub(GameStateService::class), null);
                $wealth->setGold($stage->owner, 10000);
                $rest = $this->service($db, wealth: $wealth);
                $this->runAction($rest, $stage, new Action($stage->scene,
                    parameters: ['lots.rest' => 'raid-' . $place, 'lots.restTarget' => 12]));
                self::assertFalse($rest->isDueling($stage));
                self::assertSame(
                    $place === 'room' ? 'No. Pick on someone your own size.'
                        : 'Your campaign manager pulls you aside. “Punching down is lousy optics.”',
                    $stage->paragraphs['lots.rest.message']->text,
                );
                self::assertSame(10000, $wealth->getGold($stage->owner));
                self::assertNull($stage->owner->getProperty('lots.restAttacksUsed'));
            }
        }
    }

    public function testBeatingAHigherLevelBankedSleeperStillCostsThemXp(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))->method('fetchAssociative')->willReturn([
            'account_id' => 7, 'level' => 6, 'shelter' => 'fields', 'started_at' => time(), 'raided' => 0,
        ]);
        $dice = $this->createStub(DiceBagInterface::class);
        $dice->method('throw')->willReturn(6);
        $rivals = $this->createStub(CharacterRepository::class);
        $defender = new Character(name: 'Rival', level: 6, properties: [
            HealthHandler::HealthPropertyName => 2, StatsHandler::ExperiencePropertyName => 1000,
            'bank' => ['defaults' => 500],
        ]);
        $rivals->method('find')->willReturn($defender);
        $stage = $this->stage('village');
        $stage->owner->setProperty(StatsHandler::AttackPropertyName, 100);
        $rest = $this->service($db, $dice, rivals: $rivals);
        $this->runAction($rest, $stage, new Action($stage->scene,
            parameters: ['lots.rest' => 'raid-fields', 'lots.restTarget' => 12]));
        self::assertTrue($rest->isDueling($stage));
        $this->runAction($rest, $stage, $this->action($stage, 'Attack'));
        self::assertSame(950, $defender->getProperty(StatsHandler::ExperiencePropertyName));
        self::assertSame(120, $stage->owner->getProperty(StatsHandler::ExperiencePropertyName));
        self::assertSame(['defaults' => 500], $defender->getProperty('bank'));
    }

    private function service(Connection $db, ?DiceBagInterface $dice = null,
        ?WealthHandler $wealth = null, ?CharacterRepository $rivals = null): CampaignRest
    {
        $state = $this->createStub(GameStateService::class);
        $health = new HealthHandler($state, null);
        $stats = new StatsHandler(null, $this->createStub(EquipmentHandler::class));
        $dice ??= $this->createStub(DiceBagInterface::class);
        $wealth ??= new WealthHandler($state, null);
        $rivals ??= $this->createStub(CharacterRepository::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(static fn ($class, $id) => $rivals->find($id));
        $scenes = $this->createStub(SceneRepository::class);
        $graveyard = new Scene(title: 'Political Purgatory');
        $graveyard->setProperty('lots.location', 'graveyard');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($graveyard, 2);
        $scenes->method('findByTag')->willReturn([$graveyard]);
        $pvp = new PvpOutcome($em, $wealth, $stats, new CharacterMail($db), $scenes);
        return new CampaignRest($db, $health, $stats, $dice, new ActionService(), $wealth, $rivals, $pvp);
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
        if ($place === 'inn') {
            $stage->setProperty(PoliticalInnTemplate::CHESTER_MENU, true);
        }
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
        return array_find($this->actions($stage),
            static fn (Action $action): bool => $action->title === $label);
    }

    private function labels(Stage $stage): array
    {
        return array_values(array_map(static fn (Action $action): ?string => $action->title,
            $this->actions($stage)));
    }

    private function actions(Stage $stage): array
    {
        return array_merge(...array_values(array_map(
            static fn (ActionGroup $group): array => $group->getActions(),
            $stage->actionGroups,
        )));
    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Character\EquipmentItem;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Specialty;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Commentary\ClassicColour;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\ForestDiscoveryTemplate;
use LotGD2\Game\Scene\SceneTemplate\RivalDossiers;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Game\Stage\ContextManager;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Repository\SceneRepository;
use LotGD2\Repository\SpecialtyRepository;
use LotGD2\Twig\ParseRuntime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Stopwatch\Stopwatch;

#[CoversClass(ForestDiscoveryTemplate::class)]
#[CoversClass(SpecialService::class)]
#[CoversClass(RivalDossiers::class)]
final class ForestDiscoveryTemplateTest extends TestCase
{
    private Scene $forest;
    private Scene $flowers;
    private Scene $tavern;
    private Stage $stage;
    private Character $character;
    private ForestDiscoveryTemplate $template;
    private SpecialService $specials;
    private SpecialtyHandler $specialties;
    private Specialty $research;
    private Specialty $communications;
    private ActionService $actions;
    private WealthHandler $wealth;
    private ?Character $rival;
    private int $roll = 1;
    private bool $emptyRivals = false;

    protected function setUp(): void
    {
        $this->forest = $this->scene('forest', 7);
        $this->flowers = $this->scene('flowers', 53, ForestDiscoveryTemplate::class);
        $this->tavern = $this->scene('stalkinghorse', 54, ForestDiscoveryTemplate::class);
        $this->character = new Character(name: 'Strategist', level: 1, properties: [
            HealthHandler::HealthPropertyName => 4, HealthHandler::Turns => 5, NewDay::LastNewDayProperty => 15,
        ]);
        $account = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($account, 23);
        $this->character->account = $account;
        $this->stage = new Stage(owner: $this->character, scene: $this->forest);
        $this->rival = new Character(name: 'Rival {{ Demo }}', level: 3, properties: [
            WealthHandler::GoldPropertyName => 94721, WealthHandler::GemPropertyName => 1874,
            DragonCounterHandler::CounterPropertyName => 6,
        ]);
        $this->research = new Specialty(name: 'Opposition Research');
        $this->communications = new Specialty(name: 'Communications');
        (new \ReflectionProperty(Specialty::class, 'id'))->setValue($this->research, 11);
        (new \ReflectionProperty(Specialty::class, 'id'))->setValue($this->communications, 12);

        $scenes = $this->createStub(SceneRepository::class);
        $scenes->method('findByTag')->willReturnMap([
            ['lots.flowers', [$this->flowers]], ['lots.stalkinghorse', [$this->tavern]],
        ]);
        $scenes->method('find')->willReturn($this->forest);
        $repository = $this->createStub(SpecialtyRepository::class);
        $repository->method('findBy')->willReturn([$this->communications, $this->research]);
        $repository->method('find')->willReturnCallback(fn ($id) => match ($id) {
            11 => $this->research, 12 => $this->communications, default => null,
        });

        $logger = new NullLogger();
        $dice = $this->createStub(DiceBagInterface::class);
        $dice->method('throw')->willReturnCallback(fn () => $this->roll);
        $game = $this->createStub(GameStateService::class);
        $health = new HealthHandler($game, $logger);
        $this->wealth = new WealthHandler($game, $logger);
        $equipment = new EquipmentHandler($logger);
        $equipment->setItemInSlot($this->rival, EquipmentHandler::WeaponSlot, new EquipmentItem('Door Knocking', 2, 5));
        $equipment->setItemInSlot($this->rival, EquipmentHandler::ArmorSlot, new EquipmentItem('Press Office', 5, 10));
        $characters = $this->createStub(CharacterRepository::class);
        $characters->method('listDossierRivals')->willReturnCallback(function (int $owner, int $offset, int $limit): array {
            self::assertSame(23, $owner);
            self::assertSame(6, $limit);
            if ($this->emptyRivals) {
                return [];
            }
            return $offset === 0 ? array_map(static fn (int $id): array => [
                'id' => $id, 'name' => $id === 40 ? 'Rival {{ Demo }}' : "Candidate {$id}", 'level' => 3,
            ], range(40, 45)) : [['id' => 45, 'name' => 'Candidate 45', 'level' => 3]];
        });
        $characters->method('findDossierRival')->willReturnCallback(function (int $owner, int $id): ?Character {
            self::assertSame(23, $owner);
            return $id === 40 ? $this->rival : null;
        });
        $handlers = new HandlerRegistry();
        $victories = $this->createStub(DragonCounterHandler::class);
        $victories->method('getDragonCounter')->willReturnCallback(
            static fn (Character $target): int => $target->getProperty(DragonCounterHandler::CounterPropertyName, 0));
        $handlers->addHandler(DragonCounterHandler::class, $victories);
        $dossiers = new RivalDossiers($characters, $this->wealth, $equipment, new CampaignContent($handlers, $dice));
        $this->specialties = new SpecialtyHandler($logger, $this->createStub(Security::class), new Stopwatch(), $repository);
        $this->actions = new ActionService();
        $renderer = $this->createStub(SceneRenderer::class);
        $renderer->method('render')->willReturnCallback(function (Stage $stage, Scene $scene): Stage {
            $stage->scene = $scene;
            $stage->clear();
            $this->actions->resetActionGroups($stage);
            return $stage;
        });
        $renderer->method('renderOnSceneChange')->willReturnCallback(function (Stage $stage, Scene $scene, Action $action): void {
            $this->template->setSceneChangeParameter($stage, $action, $scene);
            $this->template->onSceneChange();
        });
        $this->specials = new SpecialService($scenes, $dice, $renderer, $logger);
        $this->template = new ForestDiscoveryTemplate($health, $this->specialties, $repository, $this->specials, $dossiers);
    }

    #[TestWith([1, 'flowers'])]
    #[TestWith([2, 'stalkinghorse'])]
    public function testRareRollEntersTheRightSceneAndAddsOnlyAnOutboundRoute(int $roll, string $location): void
    {
        $this->roll = $roll;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        self::assertSame($location, $this->stage->scene->getProperty('lots.location'));
        self::assertSame(7, $this->stage->getProperty(SpecialService::StageReferrerProperty));
        self::assertSame(7, $this->actionNamed('Return to the Political Wilderness')->sceneId);
        if ($location === 'stalkinghorse') {
            self::assertStringContainsString('Corey Hogan', $this->stage->paragraphs[Stage::SceneText]->text);
            self::assertStringContainsString('what are we trying to accomplish here?', $this->stage->paragraphs[Stage::SceneText]->text);
            self::assertStringNotContainsString('good strategy comes from good analysis', $this->stage->paragraphs[Stage::SceneText]->text);
        }
        self::assertCount(0, $this->forest->sourcedConnections);
        self::assertCount(0, $this->forest->targetingConnections);
    }

    public function testOrdinaryRollAndSearchElsewhereDoNotEnterARareScene(): void
    {
        $this->roll = 4;
        self::assertFalse($this->specials->tryForestDiscovery($this->stage));
        self::assertSame($this->forest, $this->stage->scene);

        $this->stage->scene = $this->scene('village', 10);
        $this->roll = 1;
        self::assertFalse($this->specials->tryForestDiscovery($this->stage));
        self::assertSame('village', $this->stage->scene->getProperty('lots.location'));
    }

    public function testFlowersHealAndGiveTurnAtMostOncePerNewsCycle(): void
    {
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        self::assertSame(10, $this->character->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(6, $this->character->getProperty(HealthHandler::Turns));

        $this->character->setProperty(HealthHandler::HealthPropertyName, 3);
        $this->stage->scene = $this->forest;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        self::assertSame($this->flowers, $this->stage->scene);
        self::assertSame(3, $this->character->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(6, $this->character->getProperty(HealthHandler::Turns));

        $this->stage->scene = $this->forest;
        $this->character->setProperty(NewDay::LastNewDayProperty, 16);
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        self::assertSame(10, $this->character->getProperty(HealthHandler::HealthPropertyName));
        self::assertSame(7, $this->character->getProperty(HealthHandler::Turns));
        self::assertStringContainsString('Result: +7 credibility, +1 turn.', $this->stage->paragraphs['lots.discovery.flowers']->text);

        $this->stage->scene = $this->forest;
        $this->character->setProperty(NewDay::LastNewDayProperty, 17);
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        self::assertStringContainsString('Result: +1 turn. Your credibility was already full.',
            $this->stage->paragraphs['lots.discovery.flowers']->text);
    }

    public function testTavernChangesTheMainSpecialtyWithoutReplacingSkillsOrRefillingUses(): void
    {
        $this->specialties->setMainSpecialty($this->character, $this->communications);
        $this->specialties->setMainSpecialty($this->character, $this->research);
        $learned = $this->specialties->getSpecialties($this->character);
        $learned[11]->level = 7;
        $learned[11]->uses = 2;
        $learned[12]->level = 4;
        $learned[12]->uses = 1;
        $this->roll = 2;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $this->take($this->actionNamed('Rethink your specialty'));
        self::assertStringContainsString('what’s the problem you’re trying to solve?', $this->stage->paragraphs['lots.discovery.specialties']->text);
        $this->take($this->actionNamed('Switch to Communications'));
        self::assertStringContainsString('Your existing training and uses are retained.', $this->stage->paragraphs['lots.discovery.specialty']->text);

        self::assertSame($this->communications, $this->specialties->getMainSpecialty($this->character));
        self::assertSame($learned, $this->specialties->getSpecialties($this->character));
        self::assertSame([7, 2], [$learned[11]->level, $learned[11]->uses]);
        self::assertSame([4, 1], [$learned[12]->level, $learned[12]->uses]);
    }

    public function testCoreyShowsLiteralCodesAndRenderedExamples(): void
    {
        $this->roll = 2;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $this->take($this->actionNamed('Ask Corey about colour codes'));
        $lesson = $this->stage->paragraphs['lots.discovery.colours'];
        self::assertStringContainsString('Corey', $lesson->text);
        $html = (new ParseRuntime(new NullLogger(), $this->createStub(ContextManager::class)))->parse($lesson->text);
        $backtick = chr(96);
        self::assertStringContainsString($backtick . '4red' . $backtick . '0', $html);
        self::assertStringContainsString('<span class="lots-colour-red">red</span>', $html);
        self::assertStringContainsString('<span class="lots-colour-green">Green</span>', $html);
        $this->assertPalette($html, false);
        self::assertStringNotContainsString('lots-colour-orange', $html);
        $this->take($this->actionNamed('More colours'));
        $lesson = $this->stage->paragraphs['lots.discovery.colours'];
        $html = (new ParseRuntime(new NullLogger(), $this->createStub(ContextManager::class)))->parse($lesson->text);
        $this->assertPalette($html, true);
        $this->take($this->actionNamed('Back to basic colours'));
        self::assertStringContainsString('basic colour codes', $this->stage->paragraphs['lots.discovery.colours']->text);
        $this->take($this->actionNamed('Back to Corey'));
        self::assertStringContainsString('Corey Hogan at a corner table', $this->stage->paragraphs[Stage::SceneText]->text);
        $this->actionNamed('Research a rival (20 money)');
        $this->actionNamed('Return to the Political Wilderness');
    }

    private function assertPalette(string $html, bool $extended): void
    {
        foreach (ClassicColour::palette($extended) as $code => $colour) {
            $label = $colour === '' ? 'Reset (default)' : ucfirst(str_replace('-', ' ', $colour));
            $literal = htmlspecialchars(chr(96) . $code, ENT_QUOTES | ENT_HTML5);
            $sample = $colour === '' ? $label : '<span class="lots-colour-' . $colour . '">' . $label . '</span>';
            self::assertStringContainsString($literal . ' ' . $sample, $html, 'Colour code ' . $code);
        }
    }

    public function testDossierIsQuotedFirstAndOnlyDisclosesPublicRecordAndEquippedTactics(): void
    {
        $this->roll = 2;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $this->take($this->actionNamed('Research a rival (20 money)'));
        self::assertStringContainsString('one dossier per news cycle', $this->stage->paragraphs['lots.discovery.dossier']->text);
        $this->take($this->actionNamed('More rivals'));
        $this->actionNamed('Candidate 45 (Lv 3)');
        $this->take($this->actionNamed('Previous rivals'));
        $this->take($this->actionNamed('Rival  Demo (Lv 3)'));
        self::assertSame(50, $this->wealth->getGold($this->character));
        $pitch = $this->stage->paragraphs['lots.discovery.dossier']->text;
        self::assertStringContainsString('good strategy comes from good analysis, and good analysis is only possible with good data.', $pitch);
        self::assertStringContainsString('public campaign record and equipped tactics for 20 money.', $pitch);
        $payment = $this->actionNamed('Buy dossier (20 money)');
        $this->take($payment);
        self::assertSame(30, $this->wealth->getGold($this->character));

        $record = $this->stage->paragraphs['lots.discovery.dossier'];
        self::assertStringStartsWith('“Now, what you do with that information is an entirely different question.”', $record->text);
        self::assertStringNotContainsString('good strategy', $record->text);
        self::assertSame(['name', 'career', 'level', 'wins', 'offense', 'defense'], array_keys($record->context));
        self::assertSame('Door Knocking', $record->context['offense']);
        self::assertSame('Press Office', $record->context['defense']);
        self::assertSame(6, $record->context['wins']);
        self::assertStringNotContainsString('{', $record->context['name']);

        $this->take($payment);
        self::assertSame(30, $this->wealth->getGold($this->character));
        self::assertStringContainsString('You’ve already purchased a dossier this news cycle.', $this->stage->paragraphs['lots.discovery.dossier']->text);
    }

    public function testMissingDossierRivalIsNotChargedAndFlowerVisitDoesNotOfferDossiers(): void
    {
        $this->roll = 1;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $titles = array_map(static fn (Action $action): ?string => $action->title,
            $this->stage->actionGroups[ActionGroup::EMPTY]->getActions());
        self::assertNotContains('Research a rival (20 money)', $titles);

        $this->stage->scene = $this->forest;
        $this->roll = 2;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $this->take($this->actionNamed('Research a rival (20 money)'));
        $this->take($this->actionNamed('Rival  Demo (Lv 3)'));
        $pitch = $this->stage->paragraphs['lots.discovery.dossier']->text;
        self::assertStringContainsString('good strategy comes from good analysis, and good analysis is only possible with good data.', $pitch);
        self::assertStringContainsString('public campaign record and equipped tactics for 20 money.', $pitch);
        $payment = $this->actionNamed('Buy dossier (20 money)');
        $this->rival = null;
        $this->take($payment);

        self::assertSame(50, $this->wealth->getGold($this->character));
        self::assertStringContainsString('not charged', $this->stage->paragraphs['lots.discovery.dossier']->text);
    }

    public function testDossierInsufficientFundsAndEmptyRivalCopy(): void
    {
        $this->roll = 2;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $this->wealth->setGold($this->character, 19);
        $this->take($this->actionNamed('Research a rival (20 money)'));
        self::assertStringContainsString('resource allocation problem', $this->stage->paragraphs['lots.discovery.dossier']->text);
        self::assertStringContainsString('You need 20 money to purchase a dossier.', $this->stage->paragraphs['lots.discovery.dossier']->text);
        self::assertSame(19, $this->wealth->getGold($this->character));

        $this->wealth->setGold($this->character, 20);
        $this->emptyRivals = true;
        $this->take($this->actionNamed('Research a rival (20 money)'));
        self::assertStringContainsString('remarkably little to analyze', $this->stage->paragraphs['lots.discovery.dossier']->text);
        self::assertSame(20, $this->wealth->getGold($this->character));
    }

    private function take(Action $action): void
    {
        $scene = $this->stage->scene;
        $this->stage->clear();
        $this->stage->addParagraph(new Paragraph(id: Stage::SceneText, text: 'Scene renderer’s default entrance copy.'));
        $this->actions->resetActionGroups($this->stage);
        $this->template->setSceneChangeParameter($this->stage, $action, $scene);
        $this->template->onSceneChange();
        if ($scene->getProperty('lots.location') === 'stalkinghorse'
            && $action->getParameter('lots.discovery') !== 'back-to-table') {
            self::assertArrayNotHasKey(Stage::SceneText, $this->stage->paragraphs);
            self::assertNotEmpty($this->stage->paragraphs);
        }
    }

    private function actionNamed(string $title): Action
    {
        $action = array_find($this->stage->actionGroups[ActionGroup::EMPTY]->getActions(),
            static fn (Action $action): bool => $action->title === $title);
        self::assertInstanceOf(Action::class, $action);
        return $action;
    }

    private function scene(string $key, int $id, ?string $template = null): Scene
    {
        $scene = new Scene(title: ucfirst($key), templateClass: $template, properties: ['lots.location' => $key]);
        (new \ReflectionProperty(Scene::class, 'id'))->setValue($scene, $id);
        return $scene;
    }
}

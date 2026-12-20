<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Specialty;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\ForestDiscoveryTemplate;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Game\Stage\ContextManager;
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
    private int $roll = 1;

    protected function setUp(): void
    {
        $this->forest = $this->scene('forest', 7);
        $this->flowers = $this->scene('flowers', 53, ForestDiscoveryTemplate::class);
        $this->tavern = $this->scene('stalkinghorse', 54, ForestDiscoveryTemplate::class);
        $this->character = new Character(name: 'Strategist', level: 1, properties: [
            HealthHandler::HealthPropertyName => 4, HealthHandler::Turns => 5, NewDay::LastNewDayProperty => 15,
        ]);
        $this->stage = new Stage(owner: $this->character, scene: $this->forest);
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
        $health = new HealthHandler($this->createStub(GameStateService::class), $logger);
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
        $this->template = new ForestDiscoveryTemplate($health, $this->specialties, $repository, $this->specials);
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
        self::assertCount(0, $this->forest->sourcedConnections);
        self::assertCount(0, $this->forest->targetingConnections);
    }

    public function testOrdinaryRollAndSearchElsewhereDoNotEnterARareScene(): void
    {
        $this->roll = 3;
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
        $this->take($this->actionNamed('Change your main specialty'));
        $this->take($this->actionNamed('Switch to Communications'));

        self::assertSame($this->communications, $this->specialties->getMainSpecialty($this->character));
        self::assertSame($learned, $this->specialties->getSpecialties($this->character));
        self::assertSame([7, 2], [$learned[11]->level, $learned[11]->uses]);
        self::assertSame([4, 1], [$learned[12]->level, $learned[12]->uses]);
    }

    public function testChanceShowsLiteralCodesAndRenderedExamples(): void
    {
        $this->roll = 2;
        self::assertTrue($this->specials->tryForestDiscovery($this->stage));
        $this->take($this->actionNamed('Learn the colour codes'));
        $lesson = $this->stage->paragraphs['lots.discovery.colours'];
        $html = (new ParseRuntime(new NullLogger(), $this->createStub(ContextManager::class)))->parse($lesson->text);
        $backtick = chr(96);
        self::assertStringContainsString($backtick . '4red' . $backtick . '0', $html);
        self::assertStringContainsString('<span class="lots-colour-red">red</span>', $html);
        self::assertStringContainsString('<span class="lots-colour-green">green</span>', $html);
    }

    private function take(Action $action): void
    {
        $scene = $this->stage->scene;
        $this->stage->clear();
        $this->actions->resetActionGroups($this->stage);
        $this->template->setSceneChangeParameter($this->stage, $action, $scene);
        $this->template->onSceneChange();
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

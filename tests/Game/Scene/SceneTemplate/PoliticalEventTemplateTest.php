<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\PoliticalEventTemplate;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\SceneRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(PoliticalEventTemplate::class)]
final class PoliticalEventTemplateTest extends TestCase
{
    public function testChoosingTheCorrectBriefingNoteAppliesEffectsAndOffersContinue(): void
    {
        $dice = new DiceBag();
        $actions = new ActionService();
        $gameState = $this->createStub(GameStateService::class);
        $health = new HealthHandler($gameState, null);
        $stats = new StatsHandler(null, $this->createStub(EquipmentHandler::class));
        $handlers = new HandlerRegistry();
        $handlers->addHandler(DragonCounterHandler::class, new DragonCounterHandler(null, $dice, null, $health, $stats, $actions));
        $handlers->addHandler(HealthHandler::class, $health);
        $handlers->addHandler(StatsHandler::class, $stats);
        $handlers->addHandler(WealthHandler::class, new WealthHandler($gameState, null));
        $content = new CampaignContent($handlers, $dice);

        $event = array_find($content->table('events.json'), static fn (array $row): bool => $row['title'] === 'The Wrong Briefing Note');
        self::assertNotNull($event);
        $scene = new Scene(title: $event['title'], templateConfig: $event);
        $forest = new Scene(title: 'The Political Wilderness');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($forest, 42);
        $repository = $this->createStub(SceneRepository::class);
        $repository->method('find')->willReturn($forest);
        $specials = new SpecialService($repository, $dice, $this->createStub(SceneRenderer::class), $this->createStub(LoggerInterface::class));
        $template = new PoliticalEventTemplate($content, $handlers, $specials, $actions);

        $character = new Character(name: 'Testim');
        $health->setTurns($character, 30);
        $stage = new Stage(owner: $character, scene: $scene);
        $stage->setProperty(SpecialService::StageReferrerProperty, 42);
        $actions->resetActionGroups($stage);

        $template->setSceneChangeParameter($stage, new Action($scene, parameters: ['choice' => '1']), $scene);
        $template->onSceneChange();

        self::assertSame(29, $health->getTurns($character));
        self::assertSame(30, $stats->getExperience($character));
        self::assertSame('The correct note arrives before the speech.', $stage->paragraphs[$event['id'] . '.result']->text);

        $remainingActions = array_values($stage->actionGroups[ActionGroup::EMPTY]->getActions());
        self::assertCount(1, $remainingActions);
        self::assertSame('Continue', $remainingActions[0]->title);
        self::assertSame(42, $remainingActions[0]->sceneId);
    }
}

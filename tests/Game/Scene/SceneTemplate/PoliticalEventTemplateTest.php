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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(PoliticalEventTemplate::class)]
final class PoliticalEventTemplateTest extends TestCase
{
    #[TestWith(['The Wrong Briefing Note', 30, 'The correct note arrives before the speech.', null])]
    #[TestWith(['The Seat Model', 45, 'You check the sample and the seat swings back. You take the hint and put the range on the slide.', 'Corey Hogan’s handwriting'])]
    public function testEventAppliesItsStoredEffectsAndOffersContinue(
        string $title, int $expectedXp, string $result, ?string $entrance,
    ): void {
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

        $event = array_find($content->table('events.json'), static fn (array $row): bool => $row['title'] === $title);
        self::assertNotNull($event);
        if ($entrance !== null) {
            $event['choices'][0]['result'] = 'Old result saved at import';
        }
        $scene = new Scene(title: $event['title'], description: 'Old scene saved at import', templateConfig: $event);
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

        if ($entrance !== null) {
            $template->setSceneChangeParameter($stage, new Action($scene), $scene);
            $template->onSceneChange();
            self::assertStringContainsString($entrance, $stage->paragraphs[Stage::SceneText]->text);
            $actions->resetActionGroups($stage);
        }
        $template->setSceneChangeParameter($stage, new Action($scene, parameters: ['choice' => '1']), $scene);
        $template->onSceneChange();

        self::assertSame(29, $health->getTurns($character));
        self::assertSame($expectedXp, $stats->getExperience($character));
        self::assertSame($result, $stage->paragraphs[$event['id'] . '.result']->text);

        $remainingActions = array_values($stage->actionGroups[ActionGroup::EMPTY]->getActions());
        self::assertCount(1, $remainingActions);
        self::assertSame('Continue', $remainingActions[0]->title);
        self::assertSame(42, $remainingActions[0]->sceneId);
    }
}

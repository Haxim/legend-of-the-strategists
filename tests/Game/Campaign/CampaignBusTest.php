<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Campaign;

use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Campaign\CampaignBus;
use LotGD2\Game\Campaign\EmergencyEndorsement;
use LotGD2\Game\GameStateService;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SceneTemplate\ForestDiscoveryTemplate;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Repository\SceneRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(CampaignBus::class)]
final class CampaignBusTest extends TestCase
{
    private Stage $stage;
    private Character $character;
    private WealthHandler $wealth;
    private CampaignBus $bus;
    private Scene $district;
    private Scene $tavern;

    protected function setUp(): void
    {
        $this->character = new Character(level: 12, properties: [NewDay::LastNewDayProperty => 10]);
        $this->district = new Scene(title: 'The Political District');
        $this->district->setProperty('lots.location', 'village');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($this->district, 1);
        $this->tavern = new Scene(title: 'Stalkinghorse Tavern', templateClass: ForestDiscoveryTemplate::class);
        $this->tavern->setProperty('lots.location', 'stalkinghorse');
        (new \ReflectionProperty(Scene::class, 'id'))->setRawValue($this->tavern, 2);
        $this->character->stage = $this->stage = new Stage(owner: $this->character, scene: $this->district);
        $scenes = $this->createStub(SceneRepository::class);
        $scenes->method('findByTag')->willReturnMap([['lots.stalkinghorse', [$this->tavern]]]);
        $renderer = $this->createStub(SceneRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (Stage $stage, Scene $scene): Stage {
            $stage->clear();
            $stage->scene = $scene;
            return $stage;
        });
        $specials = new SpecialService($scenes, $this->createStub(DiceBagInterface::class), $renderer, new NullLogger());
        $state = $this->createStub(GameStateService::class);
        $this->wealth = new WealthHandler($state, null);
        $this->bus = new CampaignBus(new HealthHandler($state, null), $this->wealth, $specials);
    }

    public function testLatePurchaseCostsMoneyAndDefenceEndsWithCampaignVictory(): void
    {
        $this->character->level = 11;
        $this->wealth->setGold($this->character, 12000);
        self::assertFalse($this->bus->sync($this->stage));
        self::assertSame([], $this->actions());

        $this->character->level = 12;
        $this->stage->setProperty('lots.restMenu', 3);
        $this->wealth->setGold($this->character, CampaignBus::PRICE - 1);
        $this->bus->sync($this->stage);
        $buy = $this->actions()['buy'];
        self::assertFalse($this->bus->sync($this->stage));
        self::assertSame($buy, $this->actions()['buy']);
        self::assertTrue($this->bus->handle($this->stage, $buy));
        self::assertFalse(CampaignBus::owns($this->character));

        $this->wealth->setGold($this->character, 12000);
        $stats = new StatsHandler(null, $this->createStub(EquipmentHandler::class));
        $baseline = $stats->getTotalDefense($this->character);
        self::assertTrue($this->bus->handle($this->stage, $buy));
        self::assertTrue(CampaignBus::owns($this->character));
        self::assertSame(4000, $this->wealth->getGold($this->character));
        self::assertSame($baseline + 1, $stats->getTotalDefense($this->character));
        self::assertSame([], $this->actions()); // Has not discovered either stop.
        $this->bus->handle($this->stage, $buy);
        self::assertSame(4000, $this->wealth->getGold($this->character));

        $this->character->setProperty(DragonCounterHandler::CounterPropertyName, 1);
        self::assertFalse(CampaignBus::owns($this->character));
        self::assertSame($baseline, $stats->getTotalDefense($this->character));
    }

    public function testBothStopsShareAOncePerCycleTripAndDqHasTheSpoonHandles(): void
    {
        $this->wealth->setGold($this->character, 12000);
        $this->bus->sync($this->stage);
        $this->bus->handle($this->stage, $this->actions()['buy']);
        CampaignBus::discover($this->character, 'dq');
        $this->bus->sync($this->stage);
        self::assertSame(['dq'], array_keys($this->actions()));
        CampaignBus::discover($this->character, 'stalkinghorse');
        $this->bus->sync($this->stage);
        $oldTavern = $this->actions()['stalkinghorse'];

        $this->bus->handle($this->stage, $this->actions()['dq']);
        self::assertSame('The Centre Street Dairy Queen', $this->stage->title);
        self::assertStringContainsString('spoon-shaped handles', $this->stage->paragraphs[Stage::SceneText]->text);
        self::assertTrue($this->character->getProperty(EmergencyEndorsement::Held));
        self::assertSame([], $this->actions());

        // Back at the District: old travel buttons cannot spend a second trip.
        $this->stage->clear();
        $this->bus->sync($this->stage);
        self::assertSame([], $this->actions());
        self::assertTrue($this->bus->handle($this->stage, $oldTavern));
        self::assertSame($this->district, $this->stage->scene);

        $this->character->setProperty(NewDay::LastNewDayProperty, 20);
        $this->bus->sync($this->stage);
        self::assertSame(['dq', 'stalkinghorse'], array_keys($this->actions()));
        $this->bus->handle($this->stage, $this->actions()['stalkinghorse']);
        self::assertSame($this->tavern, $this->stage->scene);
        self::assertSame(1, $this->stage->getProperty(SpecialService::StageReferrerProperty));
        self::assertTrue($this->stage->getProperty(SpecialService::BusVisit));
    }

    /** @return array<string, Action> */
    private function actions(): array
    {
        $result = [];
        foreach ($this->stage->actionGroups as $group) {
            foreach ($group->getActions() as $action) {
                if (($key = $action->getParameter('lots.bus')) !== null) {
                    $result[$key] = $action;
                }
            }
        }
        return $result;
    }
}

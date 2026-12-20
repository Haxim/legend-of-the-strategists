<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\GameLoop;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\RaceHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Kernel;
use LotGD2\Repository\SceneRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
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

    private function loop(SceneRenderer $renderer, NewDay $newDay, EntityManagerInterface $manager): GameLoop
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
            $this->createStub(RaceHandler::class),
            $this->createStub(SpecialtyHandler::class),
            $this->createStub(CampaignRest::class),
        );
    }
}

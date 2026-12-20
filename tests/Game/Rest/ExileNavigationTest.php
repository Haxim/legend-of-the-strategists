<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Rest;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Scene\ExileNavigation;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use LotGD2\Repository\SceneRepository;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ExileNavigationTest extends TestCase
{
    public function testDeathComebackAndSecondDeathDoNotReuseLivingRoutes(): void
    {
        $alive = true;
        $health = $this->createStub(HealthHandler::class);
        $health->method('isAlive')->willReturnCallback(static function () use (&$alive): bool {return $alive;});
        $forest = $this->scene(1, 'forest');
        $town = $this->scene(2, 'village');
        $inn = $this->scene(3, 'inn');
        $purgatory = $this->scene(4, 'graveyard');
        $comeback = $this->scene(5, 'resurrection');
        $locations = [1 => $forest, 2 => $town, 3 => $inn, 4 => $purgatory, 5 => $comeback];
        $scenes = $this->createStub(SceneRepository::class);
        $scenes->method('find')->willReturnCallback(static fn ($id): ?Scene => $locations[$id] ?? null);
        $scenes->method('findByTag')->willReturn([$purgatory]);
        $guard = new ExileNavigation($health, $scenes);
        $character = new Character();
        $stage = new Stage(owner: $character, scene: $forest);
        $townAction = new Action($town, 'Return to the Public Square');
        $innAction = new Action($inn, 'Visit Chester’s');
        $makeComeback = new Action($comeback, 'Make a comeback');
        $rebuild = new Action($purgatory, 'Rebuild your reputation');
        $actions = new ActionGroup(id: ActionGroup::EMPTY, actions: [$townAction, $innAction]);
        $stage->addActionGroup($actions);

        self::assertTrue($guard->permits($stage, $townAction));
        $alive = false;
        self::assertFalse($guard->permits($stage, $townAction));
        self::assertTrue($guard->sanitize($stage));
        self::assertSame(['Enter Political Purgatory'], array_values(array_column($actions->getActions(), 'title')));
        self::assertFalse($guard->sanitize($stage), 'Do not replace the existing Purgatory button on every refresh.');

        $stage->scene = $purgatory;
        $actions->setActions([$townAction, $rebuild, $makeComeback]);
        self::assertTrue($guard->permits($stage, $rebuild));
        self::assertFalse($guard->permits($stage, $makeComeback));
        $character->setProperty(PoliticalWorldTemplate::FAVOUR, PoliticalWorldTemplate::COMEBACK_COST);
        self::assertTrue($guard->permits($stage, $makeComeback));
        self::assertFalse($guard->permits($stage, $townAction));

        $alive = true;
        $character->setProperty(PoliticalWorldTemplate::FAVOUR, 0);
        $stage->scene = $town;
        self::assertTrue($guard->permits($stage, $innAction));

        $alive = false;
        // A stale saved stage or button from either client must not allow town travel after a second death.
        $actions->setActions([$townAction, $innAction]);
        self::assertFalse($guard->permits($stage, $innAction));
        self::assertTrue($guard->sanitize($stage));
        self::assertSame(['Enter Political Purgatory'], array_values(array_column($actions->getActions(), 'title')));
    }

    private function scene(int $id, string $location): Scene
    {
        $scene = new Scene(title: $location);
        (new ReflectionProperty(Scene::class, 'id'))->setValue($scene, $id);
        $scene->setProperty('lots.location', $location);
        return $scene;
    }
}

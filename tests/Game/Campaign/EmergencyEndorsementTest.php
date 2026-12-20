<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Campaign;

use Doctrine\Common\Collections\ArrayCollection;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Battle\CurrentCharacterFighter;
use LotGD2\Entity\Battle\Fighter;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\Battle\BattleEvent\DamageEvent;
use LotGD2\Game\Battle\BattleEvent\DeathEvent;
use LotGD2\Game\Battle\BattleStateStatusEnum;
use LotGD2\Game\Campaign\EmergencyEndorsement;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneRenderer;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\SceneRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(EmergencyEndorsement::class)]
#[CoversClass(Battle::class)]
#[CoversClass(SpecialService::class)]
final class EmergencyEndorsementTest extends TestCase
{
    public function testRareDiscoveryFindsOneEndorsementAndDoesNotFarmIt(): void
    {
        $character = new Character(properties: [NewDay::LastNewDayProperty => 1]);
        $scene = new Scene(title: 'The Political Wilderness');
        $scene->setProperty('lots.location', 'forest');
        $stage = new Stage(owner: $character, scene: $scene);
        (new ActionService())->resetActionGroups($stage);
        $dice = $this->createMock(DiceBagInterface::class);
        $dice->expects(self::exactly(3))->method('throw')->with(100)->willReturn(3);
        $special = new SpecialService($this->createStub(SceneRepository::class), $dice, $this->createStub(SceneRenderer::class), new NullLogger());
        self::assertTrue($special->tryForestDiscovery($stage));
        self::assertSame('Continue', array_values($stage->actionGroups[ActionGroup::EMPTY]->getActions())[0]->title);
        self::assertSame('The Centre Street Dairy Queen', $stage->title);
        $copy = $stage->paragraphs[Stage::SceneText]->text;
        self::assertStringContainsString('drive-through window open', $copy);
        self::assertStringContainsString('Blizzard upside down', $copy);
        self::assertStringContainsString('Emergency Blizzard', $copy);
        self::assertFalse($special->tryForestDiscovery($stage));
        $character->setProperty(EmergencyEndorsement::Held, false);
        self::assertFalse($special->tryForestDiscovery($stage));
        $character->setProperty(NewDay::LastNewDayProperty, 2);
        self::assertTrue(EmergencyEndorsement::find($character));
    }

    public function testActualCombatConsumesItAndOnlyTheFirstDefeatIsAverted(): void
    {
        $character = new Character();
        self::assertTrue(EmergencyEndorsement::find($character));
        $state = $this->state($character);
        $state->allowsEmergencyEndorsement = true;
        $battle = $this->battle();
        $hit = fn () => new DamageEvent($state->badGuy, $state->goodGuy, ['damage' => 99]);

        $events = $battle->processBattleEvents(new ArrayCollection([$hit(), $hit()]), $state);
        self::assertSame(BattleStateStatusEnum::Undecided, $state->result);
        self::assertSame(5, $state->goodGuy->health);
        self::assertTrue($state->endorsementUsedThisRound);
        self::assertFalse($character->getProperty(EmergencyEndorsement::Held));
        self::assertCount(2, $events);
        self::assertStringContainsString('You finish the Emergency Blizzard', $events->last()->decorate()->message);

        $state->endorsementUsedThisRound = false;
        $events = $battle->processBattleEvents(new ArrayCollection([$hit()]), $state);
        self::assertSame(BattleStateStatusEnum::BadGuyWon, $state->result);
        self::assertInstanceOf(DeathEvent::class, $events->last());
    }

    public function testFinalChallengeAndPoliticalExileDoNotSpendEndorsement(): void
    {
        foreach ([false, true] as $exile) {
            $character = new Character();
            EmergencyEndorsement::find($character);
            $state = $this->state($character);
            $state->allowsEmergencyEndorsement = $exile;
            $state->exile = $exile;
            $this->battle()->processBattleEvents(new ArrayCollection([
                new DamageEvent($state->badGuy, $state->goodGuy, ['damage' => 99]),
            ]), $state);
            self::assertTrue($character->getProperty(EmergencyEndorsement::Held));
            self::assertSame(BattleStateStatusEnum::BadGuyWon, $state->result);
        }
    }

    private function state(Character $character): BattleState
    {
        $player = new CurrentCharacterFighter(name: 'Rookie', level: 1, weapon: 'Notes', health: 10, attack: 1, defense: 1);
        $player->maxHealth = 20;
        $opponent = new Fighter(name: 'Rival', level: 1, weapon: 'Speech', health: 10, attack: 1, defense: 1);
        $state = new BattleState($player, $opponent);
        $state->setCharacter($character);
        return $state;
    }

    private function battle(): Battle
    {
        // processBattleEvents consumes the already assembled events and requires no container dependencies.
        return new class extends Battle {
            public function __construct() {}
        };
    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Scene\SceneAttachment\SimpleFormAttachment;
use LotGD2\Game\Scene\SceneTemplate\HealerTemplate;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;

final class PoliticalHealerTest extends TestCase
{
    private Character $character;
    private HealerTemplate $healer;
    private Scene $scene;
    private HealthHandler $health;
    private WealthHandler $wealth;

    protected function setUp(): void
    {
        $game = $this->createStub(GameStateService::class);
        $this->health = new HealthHandler($game, null);
        $this->wealth = new WealthHandler($game, null);
        $registry = new HandlerRegistry();
        $registry->addHandler(HealthHandler::class, $this->health);
        $registry->addHandler(WealthHandler::class, $this->wealth);
        $repo = $this->createStub(AttachmentRepository::class);
        $repo->method('__call')->willReturn(new Attachment('Simple Form', SimpleFormAttachment::class));
        $this->healer = new HealerTemplate(new NullLogger(), $this->createStub(Security::class), $registry,
            attachments: $repo, actions: new ActionService());
        $this->scene = new Scene(title: 'Crisis Management', properties: ['lots.location' => 'healer']);
        $this->character = new Character(level: 3, properties: ['health' => 21, 'gold' => 10]);
    }

    private function visit(?string $op = null, mixed $amount = null): Stage
    {
        $stage = new Stage(owner: $this->character, scene: $this->scene);
        (new ActionService())->resetActionGroups($stage);
        $params = $op === null ? [] : ['op' => $op];
        if ($amount !== null) $params[SimpleFormAttachment::ActionParameterName] = ['amount' => $amount];
        $this->healer->setSceneChangeParameter($stage, new Action($this->scene, parameters: $params), $this->scene);
        $this->healer->onSceneChange();
        return $stage;
    }

    public function testThreeOptionsAndAccurateAffordabilityQuote(): void
    {
        $stage = $this->visit();
        $options = array_values($stage->actionGroups[HealerTemplate::ActionGroupPotions]->getActions());
        self::assertCount(3, $options);
        self::assertSame('Restore all (21 money)', $options[0]->title);
        self::assertSame('As much as I can afford (4 for 10 money)', $options[1]->title);
        self::assertSame('Custom amount', $options[2]->title);
        $form = $this->visit('heal-custom');
        self::assertTrue($form->attachments[0]['config']['healingAmount']);
        self::assertSame('numeric', $form->attachments[0]['config']['form'][0][2]['attr']['inputmode']);
        self::assertSame('heal-amount', (new ActionService())->getActionById($form, $form->attachments[0]['config']['actionId'])->getParameter('op'));
        self::assertSame(21, $this->health->getHealth($this->character));
    }

    #[DataProvider('fullHealingAffordable')]
    public function testAffordableOptionIsOmittedWhenFullHealingIsAffordable(int $level, int $hp, int $gold, int $price): void
    {
        $this->character->level = $level;
        $this->health->setHealth($this->character, $hp);
        $this->wealth->setGold($this->character, $gold);
        $stage = $this->visit();
        $options = array_values($stage->actionGroups[HealerTemplate::ActionGroupPotions]->getActions());
        self::assertSame(["Restore all ({$price} money)", 'Custom amount'], array_map(static fn(Action $action) => $action->title, $options));
        self::assertSame(HealerTemplate::VERSION, $stage->getProperty('lots.healerVersion'));
    }

    public static function fullHealingAffordable(): iterable
    {
        yield 'exactly enough' => [3, 21, 21, 21];
        yield 'more than enough' => [4, 18, 320, 44];
        yield 'free recovery' => [1, 4, 0, 0];
    }

    #[DataProvider('heals')]
    public function testHealOptionsRecomputeServerSideAndNeverOvercharge(string $op, mixed $amount, int $gold, int $hp, int $remainingGold): void
    {
        $this->wealth->setGold($this->character, $gold);
        $this->visit($op, $amount);
        self::assertSame($hp, $this->health->getHealth($this->character));
        self::assertSame($remainingGold, $this->wealth->getGold($this->character));
    }

    public static function heals(): iterable
    {
        yield 'full' => ['heal-all', null, 21, 30, 0];
        yield 'unaffordable full' => ['heal-all', null, 10, 21, 10];
        yield 'affordable' => ['heal-affordable', null, 10, 25, 0];
        yield 'none affordable' => ['heal-affordable', null, 2, 21, 2];
        yield 'affordable full' => ['heal-affordable', null, 100, 30, 79];
        yield 'web custom' => ['heal-amount', '3', 10, 24, 3];
        yield 'Discord custom' => ['heal-custom', '3', 10, 24, 3];
        yield 'zero' => ['heal-amount', '0', 10, 21, 10];
        yield 'negative' => ['heal-amount', '-3', 10, 21, 10];
        yield 'fraction' => ['heal-amount', '1.5', 10, 21, 10];
        yield 'too much' => ['heal-amount', '99', 100, 21, 100];
        yield 'too expensive' => ['heal-amount', '9', 10, 21, 10];
    }

    public function testHealthyAndDeadPlayersCannotUseRecoveryActions(): void
    {
        $this->health->heal($this->character);
        $stage = $this->visit('heal-all');
        self::assertStringContainsString('My next client does', $stage->paragraphs['lots.healer.healthy']->text);
        self::assertArrayNotHasKey(HealerTemplate::ActionGroupPotions, $stage->actionGroups);
        self::assertSame(10, $this->wealth->getGold($this->character));
        $this->health->setHealth($this->character, 0);
        $stage = $this->visit('heal-affordable');
        self::assertArrayNotHasKey(HealerTemplate::ActionGroupPotions, $stage->actionGroups);
        self::assertSame(0, $this->health->getHealth($this->character));
        self::assertSame(10, $this->wealth->getGold($this->character));
    }

    public function testLevelOneHealingRemainsFree(): void
    {
        $this->character->level = 1;
        $this->health->setHealth($this->character, 4);
        $this->wealth->setGold($this->character, 0);
        $this->visit('heal-affordable');
        self::assertSame(10, $this->health->getHealth($this->character));
        self::assertSame(0, $this->wealth->getGold($this->character));
    }
}

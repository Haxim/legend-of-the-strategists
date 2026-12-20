<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\CharmHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Stage\ActionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(PoliticalInnTemplate::class)]
final class PoliticalInnTemplateTest extends TestCase
{
    private Character $character;
    private CampaignContent $content;
    private PoliticalInnTemplate $inn;
    private WealthHandler $wealth;

    protected function setUp(): void
    {
        $dice = new DiceBag();
        $this->content = new CampaignContent(new HandlerRegistry(), $dice);
        $this->character = new Character(name: 'Player', level: 1);
        $this->wealth = new WealthHandler($this->createStub(GameStateService::class), null);
        $this->inn = new PoliticalInnTemplate($this->content, new CharmHandler(new NullLogger()), $this->wealth, $dice);
    }

    public function testOpeningAndChesterActionsUseDistinctCopyOnAnExistingScene(): void
    {
        $entry = $this->visit();
        self::assertStringContainsString('correcting the date', $entry->paragraphs[Stage::SceneText]->text);
        self::assertSame(PoliticalInnTemplate::VERSION, $entry->getProperty('lots.innVersion'));
        self::assertStringContainsString('I kept the invoice', $this->visit('chester')->paragraphs['lots.inn.chester']->text);
        self::assertStringContainsString('listening tour', $this->visit('socialize')->paragraphs['lots.inn.chester']->text);
        self::assertContains('Talk to Chester', $this->labels($entry));
    }

    public function testAnnaliseStillOffersTheFourNetworkingChoices(): void
    {
        $stage = $this->visit('annalise');
        self::assertStringContainsString('second opinion', $stage->paragraphs['lots.inn.annalise']->text);
        foreach ($this->content->table('world.json')['hospitality']['dialogue']['actions'] as $choice) {
            self::assertContains($choice['label'], $this->labels($stage));
        }
    }

    public function testRoomKeepsPriceAndOnlyChargesOnce(): void
    {
        $this->wealth->setGold($this->character, 0);
        self::assertStringContainsString('10 money', $this->visit('room')->paragraphs['lots.inn.room']->text);
        $this->wealth->setGold($this->character, 20);
        self::assertContains('Pay 10 money', $this->labels($this->visit('room')));
        self::assertStringContainsString('The door sticks', $this->visit('pay-room')->paragraphs['lots.inn.room']->text);
        $this->visit('pay-room');
        self::assertSame(10, $this->wealth->getGold($this->character));
    }

    private function visit(?string $operation = null): Stage
    {
        $location = array_find($this->content->table('world.json')['locations'],
            static fn (array $row): bool => $row['upstream_key'] === 'inn');
        $scene = new Scene(title: $location['name'], templateConfig: ['lots.actions' => $location['actions']]);
        $stage = new Stage(owner: $this->character, scene: $scene);
        $stage->addParagraph(new Paragraph(id: Stage::SceneText, text: 'Old copy stored in the database.'));
        (new ActionService())->resetActionGroups($stage);
        $this->inn->setSceneChangeParameter($stage,
            new Action($scene, parameters: $operation === null ? [] : ['hospitality' => $operation]), $scene);
        $this->inn->onSceneChange();

        return $stage;
    }

    private function labels(Stage $stage): array
    {
        return array_map(static fn (Action $action): ?string => $action->title,
            $stage->actionGroups[ActionGroup::EMPTY]->getActions());
    }
}

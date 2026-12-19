<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Character;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Event\CharacterChangeEvent;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Character\CharacterTitleService;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Random\DiceBagInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(CharacterTitleService::class)]
class CharacterTitleServiceTest extends TestCase
{
    private function service(): CharacterTitleService
    {
        $handlers = new HandlerRegistry();
        $counter = $this->createStub(DragonCounterHandler::class);
        $counter->method('getDragonCounter')->willReturnCallback(
            static fn (Character $character): int => $character->getProperty('dragonCounter', 0),
        );
        $handlers->addHandler(DragonCounterHandler::class, $counter);

        return new CharacterTitleService(new CampaignContent($handlers, $this->createStub(DiceBagInterface::class)));
    }

    #[TestWith([0, 'Intern'])]
    #[TestWith([1, 'Trustee Campaigner'])]
    #[TestWith([40, 'Legend of the Strategists'])]
    public function testCareerTitleReplacesLegacyStoredRank(int $victories, string $expected): void
    {
        $character = new Character(name: 'Alex', title: 'Farmboy', suffix: 'Jr.', properties: ['dragonCounter' => $victories]);
        $service = $this->service();

        $this->assertSame($expected . ' Alex Jr.', $service->getCompleteName($character));
        $service->setNextTitle($character);
        $this->assertSame($expected, $character->title);
    }

    public function testVictoryAnnouncesAndStoresTheNewCareerTitle(): void
    {
        $character = new Character(name: 'Alex', title: 'Farmboy');
        $character->setProperty('dragonCounter', 1);
        $before = clone $character;
        $stage = new Stage();

        $this->service()->onDragonKill(new CharacterChangeEvent($character, $before, $stage));

        $this->assertSame('Trustee Campaigner', $character->title);
        $paragraph = $stage->paragraphs[CharacterTitleService::DragonKillTitleChangeParagraph];
        $this->assertSame(['fullName' => 'Trustee Campaigner Alex'], $paragraph->context);
    }
}

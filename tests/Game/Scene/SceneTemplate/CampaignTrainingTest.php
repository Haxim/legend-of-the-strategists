<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneTemplate\TrainingTemplate;
use LotGD2\Repository\AttachmentRepository;
use LotGD2\Repository\MasterRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[CoversClass(TrainingTemplate::class)]
final class CampaignTrainingTest extends TestCase
{
    #[TestWith([42, false, 'Earn 58 more XP'])]
    #[TestWith([100, false, 'Win to level up'])]
    #[TestWith([100, true, 'already attempted training'])]
    public function testArrivalMakesProgressAndTheLevellingActionExplicit(int $xp, bool $seen, string $expected): void
    {
        $handlers = new HandlerRegistry();
        $dice = new DiceBag();
        $settings = $this->createStub(GameStateService::class);
        $health = new HealthHandler($settings, null);
        $stats = new StatsHandler(null, new EquipmentHandler(new NullLogger()));
        $legacy = $this->createStub(DragonCounterHandler::class);
        $legacy->method('getChoices')->willReturn([]);
        $handlers->addHandler(DragonCounterHandler::class, $legacy);
        $handlers->addHandler(HealthHandler::class, $health);
        $handlers->addHandler(StatsHandler::class, $stats);
        $handlers->addHandler(EquipmentHandler::class, new EquipmentHandler(new NullLogger()));
        $template = new TrainingTemplate($this->createStub(Security::class), new NullLogger(),
            $this->createStub(EventDispatcherInterface::class), $this->createStub(AttachmentRepository::class),
            $this->createStub(MasterRepository::class), $this->createStub(Battle::class),
            $handlers, $settings, new CampaignContent($handlers, $dice),
        );

        $character = new Character(name: 'New volunteer');
        $stats->setExperience($character, $xp);
        $template->setSeenMaster($character, $seen);
        $scene = new Scene(title: 'The Backroom');
        $scene->setProperty('lots.location', 'training');
        $stage = new Stage(owner: $character, scene: $scene);
        $stage->addParagraph(new Paragraph(id: Stage::SceneText, text: 'Existing training scene.'));
        $template->setSceneChangeParameter($stage, new Action($scene), $scene);
        $template->onSceneChange();

        $progress = $stage->paragraphs['lots.training.progress'];
        self::assertStringContainsString("Level 1 → 2: {$xp} / 100 XP. Mentor: Volunteer Captain.", $progress->text);
        self::assertStringContainsString($expected, $progress->text);
        $opening = $stage->paragraphs[Stage::SceneText]->text;
        if ($xp === 100 && !$seen) {
            self::assertStringStartsWith('“Okay. You’ve got the experience.', $opening);
            self::assertStringContainsString('The other question, which I said I wasn’t going to ask,', $opening);
        } else {
            self::assertSame('Existing training scene.', $opening);
        }
        self::assertContains('Challenge mentor to level up',
            array_column($stage->actionGroups[TrainingTemplate::ActionGroupTraining]->getActions(), 'title'));
    }
}

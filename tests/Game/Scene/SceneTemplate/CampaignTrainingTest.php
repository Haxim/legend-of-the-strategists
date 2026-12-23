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
        [$template, $stage, $scene, $stats] = $this->fixture(1, $xp, $seen);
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
        $template->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'ask']), $scene);
        $template->onSceneChange();
        $paragraphs = array_values($stage->paragraphs);
        self::assertStringContainsString('Volunteer Captain.', $paragraphs[0]->text);
        self::assertStringContainsString('knock on doors', $paragraphs[0]->text);
        self::assertStringStartsWith("Experience: {$xp} / 100.", $paragraphs[1]->text);
        self::assertStringContainsString(match (true) {
            $seen => 'already attempted training',
            $xp < 100 => 'Earn 58 more experience',
            default => 'Win to advance to level 2',
        }, $paragraphs[1]->text);
    }

    #[TestWith([1, 'Volunteer Captain', 'Saturday'])]
    #[TestWith([2, 'School Council Veteran', 'parents'])]
    #[TestWith([3, 'Riding Organizer', 'party members'])]
    #[TestWith([4, 'Constituency Assistant', 'constituent'])]
    #[TestWith([5, 'Field Director', 'volunteers'])]
    #[TestWith([6, 'Communications Advisor', 'off message'])]
    #[TestWith([7, 'Policy Advisor', 'budget'])]
    #[TestWith([8, 'Campaign Manager', 'riding'])]
    #[TestWith([9, 'Senior Press Secretary', 'reporter'])]
    #[TestWith([10, 'Legislative Strategist', 'legislature'])]
    #[TestWith([11, 'National Field Director', 'national campaign'])]
    #[TestWith([12, 'Chief of Staff', 'caucus'])]
    #[TestWith([13, 'Veteran Campaign Strategist', 'campaign is in trouble'])]
    #[TestWith([14, 'Strategists Training Panel', 'incomplete information'])]
    public function testEveryMentorExplainsTheirOwnChallenge(int $level, string $mentor, string $detail): void
    {
        [$template, $stage, $scene, $stats] = $this->fixture($level, 999999, false);
        if ($level === 3) {
            $stats->setExperience($stage->owner, 1104);
        }
        $template->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'ask']), $scene);
        $template->onSceneChange();
        $paragraphs = array_values($stage->paragraphs);
        self::assertCount(2, $paragraphs);
        self::assertStringContainsString($mentor, $paragraphs[0]->text);
        self::assertStringContainsString($detail, $paragraphs[0]->text);
        self::assertStringContainsString('Win to advance to level ' . ($level + 1), $paragraphs[1]->text);
        if ($level === 3) {
            self::assertStringStartsWith('Experience: 1,104 / 1,002.', $paragraphs[1]->text);
        }
    }

    private function fixture(int $level, int $xp, bool $seen): array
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

        $character = new Character(name: 'New volunteer', level: $level);
        $stats->setExperience($character, $xp);
        $template->setSeenMaster($character, $seen);
        $scene = new Scene(title: 'The Backroom');
        $scene->setProperty('lots.location', 'training');
        $stage = new Stage(owner: $character, scene: $scene);
        $stage->addParagraph(new Paragraph(id: Stage::SceneText, text: 'Existing training scene.'));
        return [$template, $stage, $scene, $stats];

    }
}

<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Social;

use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Social\PodcastSigns;
use LotGD2\Security\PatronRoomAccess;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PodcastSignsTest extends TestCase
{
    public function testSignsAreSpecificToTheSceneAndDoNotCreateActions(): void
    {
        foreach ([
            'village' => ['The Strategists', 'Balance of Power', 'Ministry of Podcasts'],
            'inn' => ['The Strategists', 'Balance of Power'],
            'stalkinghorse' => ['Ministry of Podcasts'],
            'forest' => [],
        ] as $location => $titles) {
            $stage = self::stage($location);
            $shows = array_merge(...array_column(PodcastSigns::forStage($stage), 'shows'));
            self::assertSame($titles, array_column($shows, 'title'));
            self::assertSame([], $stage->actionGroups);
            self::assertSame([], $stage->paragraphs);
        }
    }

    public function testSignsDoNotAppearInRestrictedOrActiveGameStates(): void
    {
        foreach ([
            ['village', 'lots.sleeping', 'fields'],
            ['village', 'lots.restDuel', ['name' => 'Opponent']],
            ['inn', PatronRoomAccess::INSIDE, true],
            ['inn', PoliticalInnTemplate::TALK_SHOP, true],
        ] as [$location, $property, $state]) {
            $stage = self::stage($location);
            $stage->setProperty($property, $state);
            self::assertSame([], PodcastSigns::forStage($stage));
        }
    }

    public function testWebNoticeboardRendersOnlyExplicitSecureLinks(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $template = 'component/Live/_PodcastSigns.html.twig';
        $html = $twig->render($template, ['signs' => PodcastSigns::forStage(self::stage('village'))]);
        self::assertStringContainsString('Public Square noticeboard', $html);
        self::assertSame(3, substr_count($html, 'href="https://podcasts.apple.com/ca/podcast/'));
        self::assertSame(3, substr_count($html, 'target="_blank" rel="noopener noreferrer"'));
        self::assertStringNotContainsString('<button', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertSame('', trim($twig->render($template, ['signs' => []])));
    }

    private static function stage(string $location): Stage
    {
        $scene = new Scene(title: 'Test scene');
        $scene->setProperty('lots.location', $location);
        return new Stage(scene: $scene);
    }
}

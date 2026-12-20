<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Social;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Social\PodcastReleases;
use PHPUnit\Framework\TestCase;

final class PodcastReleasesTest extends TestCase
{
    public function testOnlyRecentPublishedPublicEpisodesUseSafePermalinks(): void
    {
        $now = strtotime('2026-12-20T23:00:00Z');
        $item = static fn (string $id, string $title, string $when, string $link): string =>
            '<item><guid>' . $id . '</guid><title>' . $title . '</title><pubDate>' . $when . '</pubDate>'
            . '<link>' . $link . '</link><enclosure url="https://audio.example.test/example.mp3" /></item>';
        $new = $item('real', 'An episode', '20 Dec 2026 21:00:00 GMT',
            'https://play.acast.com/s/strategistspod/valid-episode?ref=social');
        $xml = '<rss><channel>' . $new . $new
            . $item('duplicate', 'Ministry of Podcasts: Episode 8', '20 Dec 2026 21:00:00 GMT', 'https://shows.acast.com/strategistspod/episodes/simulcast')
            . $item('archived', 'Old item', '01 Dec 2026 22:00:00 GMT', 'https://shows.acast.com/strategistspod/episodes/old')
            . $item('future', 'Scheduled item', '21 Dec 2026 22:00:00 GMT', 'https://shows.acast.com/strategistspod/episodes/later')
            . $item('bad', 'Unexpected link', '20 Dec 2026 21:00:00 GMT', 'https://example.test/episode')
            . '</channel></rss>';
        $parsed = PodcastReleases::parse('strategistspod', $xml, $now);
        self::assertCount(1, $parsed);
        self::assertSame('An episode', $parsed[0]['title']);
        self::assertSame('https://shows.acast.com/strategistspod/episodes/valid-episode', $parsed[0]['url']);
        $this->expectException(\UnexpectedValueException::class);
        PodcastReleases::parse('strategistspod', '<!DOCTYPE rss><rss><channel /></rss>', $now);
    }

    public function testLeahMentionsTheNewestBalanceOfPowerOncePerCharacter(): void
    {
        $db = $this->createMock(Connection::class);
        $row = [
            'id' => str_repeat('a', 64), 'show_id' => 'balanceofpower', 'title' => 'Episode title',
            'url' => 'https://shows.acast.com/balanceofpower/episodes/an-episode', 'published_at' => 1000,
        ];
        $new = array_replace($row, ['id' => str_repeat('b', 64), 'title' => 'Next episode']);
        $db->expects(self::exactly(3))->method('fetchAssociative')->willReturnOnConsecutiveCalls($row, $row, $new);
        $podcasts = new PodcastReleases($db);
        $character = new Character();
        $first = new Stage();
        $podcasts->leah($first, $character, 1100);
        self::assertSame(PodcastReleases::LEAH_LINE, array_values($first->paragraphs)[0]->text);
        self::assertSame($row['url'], array_values($first->paragraphs)[0]->kwargs['podcastEpisode']['url']);
        $repeat = new Stage();
        $podcasts->leah($repeat, $character, 1200);
        self::assertSame([], $repeat->paragraphs);
        $next = new Stage();
        $podcasts->leah($next, $character, 1300);
        self::assertSame('Next episode', array_values($next->paragraphs)[0]->kwargs['podcastEpisode']['title']);
    }

    public function testEmptyBriefingAddsNoPromotion(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchAllAssociative')->willReturn([]);
        $stage = new Stage();
        self::assertSame(0, (new PodcastReleases($db))->briefing($stage, 1000));
        self::assertSame([], $stage->paragraphs);
    }
}

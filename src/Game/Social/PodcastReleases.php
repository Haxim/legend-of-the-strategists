<?php
declare(strict_types=1);

namespace LotGD2\Game\Social;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;

final readonly class PodcastReleases
{
    // Canonical public feeds, not the site's show-directory links.
    public const array SHOWS = [
        'strategistspod' => 'The Strategists',
        'balanceofpower' => 'Balance of Power',
        'ministry-of-podcasts' => 'Ministry of Podcasts',
    ];
    private const int BRIEFING_WINDOW = 48 * 3600;
    private const int LEAH_WINDOW = 7 * 86400;
    private const string LEAH_SEEN = 'lots.leahPodcastEpisode';
    public const string LEAH_LINE = '“Have you listened to the new Balance of Power yet? Here, save it for the bus.”';

    public function __construct(private Connection $db) {}

    /** @return list<array{id: string, show_id: string, title: string, url: string, published_at: int}> */
    public static function parse(string $show, string $xml, int $now): array
    {
        if (!isset(self::SHOWS[$show]) || stripos($xml, '<!DOCTYPE') !== false) {
            throw new \UnexpectedValueException('Unrecognized podcast feed.');
        }
        $feed = @simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_NOCDATA);
        if ($feed === false || !isset($feed->channel)) {
            throw new \UnexpectedValueException('Invalid podcast RSS.');
        }
        $episodes = [];
        foreach ($feed->channel->item as $item) {
            $title = preg_replace('/\s+/u', ' ', trim(strip_tags((string) $item->title))) ?? '';
            $guid = trim((string) $item->guid);
            $published = strtotime((string) $item->pubDate);
            $episodeShow = $show;
            // Ministry releases can appear first (or only) in the flagship feed.
            if ($show === 'strategistspod' && preg_match('/^ministry of podcasts\s*:\s*(episode\s+\d+.*)$/i', $title, $simulcast)) {
                $episodeShow = 'ministry-of-podcasts';
                $title = $simulcast[1];
            }
            $url = self::episodeUrl(trim((string) $item->link), $episodeShow);
            if (!$published || $published < $now - self::LEAH_WINDOW || $published > $now
                || $guid === '' || $title === '' || $url === null || !isset($item->enclosure['url'])) {
                continue;
            }
            if ($episodeShow === 'strategistspod' && preg_match('/^balance of power\b/i', $title)) {
                continue;
            }
            $identity = $episodeShow === 'ministry-of-podcasts' && preg_match('/^episode\s+0*(\d+)\b/i', $title, $number)
                ? 'episode:' . $number[1] : $guid;
            $id = hash('sha256', $episodeShow . "\n" . $identity);
            $episodes[$id] = [
                'id' => $id, 'show_id' => $episodeShow, 'title' => mb_substr($title, 0, 140),
                'url' => $url, 'published_at' => $published,
            ];
        }
        return array_values($episodes);
    }

    /** Accept only direct HTTPS episode permalinks, with no queries, credentials or markup. */
    public static function episodeUrl(string $url, string $show): ?string
    {
        if (!isset(self::SHOWS[$show])) {
            return null;
        }
        if ($show === 'ministry-of-podcasts'
            && preg_match('~\Ahttps://(?:shows\.acast\.com/strategistspod/episodes|play\.acast\.com/s/strategistspod)/(ministry-of-podcasts-episode-[a-z0-9_-]{1,140})/?(?:[?#].*)?\z~i', $url, $m)) {
            return 'https://shows.acast.com/strategistspod/episodes/' . $m[1];
        }
        $slug = preg_quote($show, '~');
        if (preg_match('~\Ahttps://shows\.acast\.com/' . $slug . '/episodes/([a-z0-9_-]{1,180})/?(?:[?#].*)?\z~i', $url, $m)
            || preg_match('~\Ahttps://play\.acast\.com/s/' . $slug . '/([a-z0-9_-]{1,180})/?(?:[?#].*)?\z~i', $url, $m)) {
            return 'https://shows.acast.com/' . $show . '/episodes/' . $m[1];
        }
        return null;
    }

    public function store(array $episodes): int
    {
        $added = 0;
        foreach ($episodes as $episode) {
            try {
                $added += $this->db->insert('lots_podcast_episode', $episode);
            } catch (UniqueConstraintViolationException) {
                // The same item can arrive on every poll. Keep the original observation.
            }
        }
        return $added;
    }

    public function briefing(Stage $stage, ?int $now = null): int
    {
        $now ??= time();
        $entries = $this->db->fetchAllAssociative(
            'SELECT id, show_id, title, url, published_at FROM lots_podcast_episode'
            . ' WHERE published_at BETWEEN ? AND ? ORDER BY published_at DESC, id ASC LIMIT 3',
            [$now - self::BRIEFING_WINDOW, $now],
        );
        $shown = 0;
        foreach ($entries as $entry) {
            $shown += (int) $this->add($stage, $entry, MorningBriefing::formatTimestamp((int) $entry['published_at'])
                . ' · New from ' . (self::SHOWS[$entry['show_id']] ?? 'the network') . ':');
        }
        return $shown;
    }

    public function leah(Stage $stage, Character $character, ?int $now = null): void
    {
        $now ??= time();
        $entry = $this->db->fetchAssociative(
            'SELECT id, show_id, title, url, published_at FROM lots_podcast_episode'
            . ' WHERE show_id = ? AND published_at BETWEEN ? AND ? ORDER BY published_at DESC, id ASC LIMIT 1',
            ['balanceofpower', $now - self::LEAH_WINDOW, $now],
        );
        if ($entry && $character->getProperty(self::LEAH_SEEN) !== $entry['id']
            && $this->add($stage, $entry, self::LEAH_LINE)) {
            $character->setProperty(self::LEAH_SEEN, $entry['id']);
        }
    }

    private function add(Stage $stage, array $entry, string $text): bool
    {
        $url = self::episodeUrl($entry['url'], $entry['show_id']);
        if ($url === null) {
            return false;
        }
        $stage->addParagraph(new Paragraph(id: 'lots.podcast.' . $entry['id'], text: $text,
            kwargs: ['plainText' => true, 'podcastEpisode' => ['title' => $entry['title'], 'url' => $url]]));
        return true;
    }
}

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
            $url = self::episodeUrl(trim((string) $item->link), $show);
            if (!$published || $published < $now - self::LEAH_WINDOW || $published > $now
                || $guid === '' || $title === '' || $url === null || !isset($item->enclosure['url'])) {
                continue;
            }
            // Don't announce a network simulcast as a second flagship episode.
            if ($show === 'strategistspod' && preg_match('/^(ministry of podcasts|balance of power)\b/i', $title)) {
                continue;
            }
            $id = hash('sha256', $show . "\n" . $guid);
            $episodes[$id] = [
                'id' => $id, 'show_id' => $show, 'title' => mb_substr($title, 0, 140),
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

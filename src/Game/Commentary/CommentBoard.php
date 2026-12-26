<?php
declare(strict_types=1);

namespace LotGD2\Game\Commentary;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Rest\CampaignRest;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Security\PatronRoomAccess;

final readonly class CommentBoard
{
    public const string PURGATORY = 'graveyard';

    public const array LOCATIONS = [
        'inn' => 'Chester’s',
        'flowers' => 'Field of Flowers',
        'stalkinghorse' => 'Stalkinghorse Tavern',
        self::PURGATORY => 'Political Purgatory',
        PatronRoomAccess::BOARD => 'Patreon Back Room',
    ];

    public const array LABELS = [
        'inn' => 'Bar Talk',
        'flowers' => 'Read the Flowers',
        'stalkinghorse' => 'Table Notes',
        self::PURGATORY => 'Purgatory Board',
        PatronRoomAccess::BOARD => 'Back Room Board',
    ];

    public function __construct(
        private Connection $db,
        private HealthHandler $health,
        private ?PatronRoomAccess $patronAccess = null,
    ) {
    }

    public static function isRestricted(string $location): bool
    {
        return in_array($location, [PatronRoomAccess::BOARD, self::PURGATORY], true);
    }

    public function location(?Stage $stage): ?string
    {
        if (isset($stage?->actionGroups[CampaignRest::RIVAL_MENU]) || $stage?->getProperty('lots.sleeping') || $stage?->getProperty('lots.restDuel') || PoliticalInnTemplate::isTalkingShop($stage) || PoliticalInnTemplate::isChesterMenu($stage)) {
            return null;
        }
        foreach ($stage?->attachments ?? [] as $attachment) {
            $battle = $attachment['data']['battleState'] ?? null;
            if ($battle instanceof BattleState && !$battle->isOver()) {
                return null;
            }
        }
        if (PatronRoomAccess::isInside($stage)) {
            return $this->patronAccess?->allows($stage->owner) ? PatronRoomAccess::BOARD : null;
        }
        $location = $stage?->scene?->getProperty('lots.location');
        if ($location === self::PURGATORY) {
            $owner = $stage->owner;
            return $owner instanceof Character && !$this->health->isAlive($owner) ? $location : null;
        }
        return is_string($location) && isset(self::LOCATIONS[$location]) ? $location : null;
    }

    /** @return list<array<string, mixed>> */
    public function recent(string $location, int $limit = 20, ?Character $viewer = null): array
    {
        if (self::isRestricted($location) && $this->location($viewer?->stage) !== $location) {
            return [];
        }
        $limit = max(1, min(20, $limit));
        $rows = $this->db->fetchAllAssociative(
            'SELECT p.body, p.created_at, c.name FROM scene_comment p JOIN `character` c ON c.id = p.author_id
             WHERE p.location = ? ORDER BY p.id DESC LIMIT ' . $limit,
            [$location],
        );

        return array_map(static fn (array $row): array => $row + [
            'segments' => ClassicColour::segments((string) $row['body']),
            'plain' => ClassicColour::plain((string) $row['body']),
        ], $rows);
    }

    /** Return a player-facing validation message, or null when posted. */
    public function post(Character $character, string $location, string $body): ?string
    {
        if (!isset(self::LOCATIONS[$location]) || $character->id === null || $character->account?->getId() === null
            || (self::isRestricted($location) && $this->location($character->stage) !== $location)
        ) {
            return 'That board is not available.';
        }
        if (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > 400) {
            return 'Keep the post to 400 characters or fewer.';
        }
        $body = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $body) ?? '');
        if (trim(ClassicColour::plain($body)) === '') {
            return 'Write something before posting.';
        }

        return $this->db->transactional(function () use ($character, $location, $body): ?string {
            $author = $character->id;
            // Both clients serialize posting for the same character before checking cooldown.
            if (!$this->db->fetchOne('SELECT id FROM `character` WHERE id = ? AND account_id = ? FOR UPDATE', [
                $author, $character->account->getId(),
            ])) {
                return 'That character is not available.';
            }
            $now = time();
            $latest = $this->db->fetchOne('SELECT MAX(created_at) FROM scene_comment WHERE author_id = ?', [$author]);
            if ($latest && strcmp((string) $latest, gmdate('Y-m-d H:i:s', $now - 15)) > 0) {
                return 'Wait 15 seconds between posts.';
            }
            $this->db->insert('scene_comment', [
                'author_id' => $author,
                'location' => $location,
                'body' => $body,
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]);

            return null;
        });
    }
}

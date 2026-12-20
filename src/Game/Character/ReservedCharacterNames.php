<?php
declare(strict_types=1);

namespace LotGD2\Game\Character;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ReservedCharacterNames
{
    public const string MESSAGE = 'That name is reserved for The Strategists cast or an in-game character. Try a different one.';

    /** Keys are deployment configuration keys; aliases are normalized full-name matches. */
    private const array ALIASES = [
        'corey' => ['corey', 'hogan', 'coreyhogan', 'hogancorey', 'chogan'],
        'carter' => ['carter', 'stephen', 'stephencarter', 'carterstephen', 'scarter'],
        'shannon' => ['shannon', 'phillips', 'shannonphillips', 'phillipsshannon', 'sphillips'],
        'zain' => ['zain', 'velji', 'zainvelji', 'veljizain', 'zvelji'],
        'annalise' => ['annalise', 'klingbeil', 'annaliseklingbeil', 'klingbeilannalise', 'aklingbeil'],
        'leah' => ['leah', 'ward', 'leahward', 'wardleah', 'lward'],
        'haxim' => ['haxim', 'producerhaxim', 'haximproducer'],
        'chester' => ['chester', 'chesters', 'chesterbartender', 'chesterthebartender'],
    ];

    public function __construct(
        #[Autowire(env: 'LOTS_CAST_DISCORD_IDS')]
        private string $configuredDiscordIds = '',
    ) {
    }

    public function isUnavailable(string $name, ?string $linkedDiscordId): bool
    {
        // Compatibility folding covers fullwidth input, and dropping separators
        // and marks treats "Corey Hogan", "corey_hogan" and "Córéy.Hógan" alike.
        $name = \Normalizer::normalize($name, \Normalizer::FORM_KD) ?: $name;
        $name = preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($name, 'UTF-8')) ?? '';
        $name = preg_replace('/\p{Nd}+$/u', '', $name) ?? '';
        foreach (self::ALIASES as $cast => $aliases) {
            if (!in_array($name, $aliases, true)) {
                continue;
            }

            $configured = json_decode($this->configuredDiscordIds, true, 32, JSON_BIGINT_AS_STRING);
            $allowedId = is_array($configured) ? ($configured[$cast] ?? null) : null;

            return $linkedDiscordId === null
                || (!is_string($allowedId) && !is_int($allowedId))
                || !preg_match('/^[0-9]{17,20}$/D', (string) $allowedId)
                || $linkedDiscordId !== (string) $allowedId;
        }

        return false;
    }
}

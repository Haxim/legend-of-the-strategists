<?php
declare(strict_types=1);

namespace LotGD2\Twig;

use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Version the hand-authored game skin assets that are not built by Encore. */
final class LotsAssetVersion implements VersionStrategyInterface
{
    private array $versions = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function getVersion(string $path): string
    {
        if (!in_array($path, ['lots/game.css', 'lots/theme.js', 'lots/shortcuts.js', 'favicon.ico', 'lots/favicon-32.png', 'lots/apple-touch-icon.png'], true)) {
            return '';
        }

        return $this->versions[$path] ??= substr(hash_file('sha256', $this->projectDir . '/public/' . $path) ?: '', 0, 16);
    }

    public function applyVersion(string $path): string
    {
        $version = $this->getVersion($path);

        return $version === '' ? $path : $path . '?v=' . $version;
    }
}

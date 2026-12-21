<?php
declare(strict_types=1);

namespace LotGD2\Deployment;

use RuntimeException;
use Symfony\Component\Process\Process;

final class BuildRevision
{
    public static function fromCheckout(string $projectDir): ?string
    {
        // Do not pick up a parent checkout when the app is shipped without Git metadata.
        if (!file_exists($projectDir . '/.git')) {
            return null;
        }

        // Rackbox warms the Symfony cache as www-data from a host-owned bind mount.
        $git = new Process(
            ['git', '-c', 'safe.directory=' . $projectDir, 'rev-parse', '--verify', 'HEAD'],
            cwd: $projectDir,
            timeout: 2,
        );
        try {
            if ($git->run() !== 0) {
                return null;
            }
        } catch (RuntimeException) {
            return null;
        }

        $revision = trim($git->getOutput());

        return preg_match('/\A[0-9a-f]{40}\z/', $revision) === 1 ? $revision : null;
    }
}

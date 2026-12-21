<?php
declare(strict_types=1);

namespace LotGD2\Tests\Deployment;

use LotGD2\Deployment\BuildRevision;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class BuildRevisionTest extends TestCase
{
    public function testReadsTheCheckedOutRevisionIncludingDetachedHead(): void
    {
        $files = new Filesystem();
        $checkout = sys_get_temp_dir() . '/lots-build-test-' . bin2hex(random_bytes(8));
        $files->mkdir($checkout);
        try {
            if ((new Process(['git', '--version']))->run() !== 0) {
                self::markTestSkipped('Git is needed to create the checkout fixture.');
            }
            $git = static fn (array $args): Process => new Process(['git', ...$args], cwd: $checkout);
            $git(['init', '-q'])->mustRun();
            $git(['-c', 'user.name=test', '-c', 'user.email=test@example.test', 'commit', '--allow-empty', '-qm', 'fixture'])->mustRun();
            $sha = trim($git(['rev-parse', 'HEAD'])->mustRun()->getOutput());
            self::assertSame($sha, BuildRevision::fromCheckout($checkout));

            $git(['switch', '--detach', '-q', $sha])->mustRun();
            self::assertSame($sha, BuildRevision::fromCheckout($checkout));

            // A packaged app nested in a checkout must not report its parent's SHA.
            $packaged = $checkout . '/packaged';
            $files->mkdir($packaged);
            self::assertNull(BuildRevision::fromCheckout($packaged));
        } finally {
            $files->remove($checkout);
        }
    }
}

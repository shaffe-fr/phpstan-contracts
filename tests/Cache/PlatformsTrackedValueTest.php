<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Cache;

use FilesystemIterator;
use PhpstanContracts\Tests\Support\RequiresZ3;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * A method with a contract keeps the set of systems the proofs cover in PHPStan's result cache, so that a
 * change of the set re-analyses it, and a method without a contract keeps nothing.
 */
final class PlatformsTrackedValueTest extends TestCase
{
    use RequiresZ3;

    private string $project = '';

    protected function tearDown(): void
    {
        if ($this->project !== '' && is_dir($this->project)) {
            self::remove($this->project);
        }
    }

    public function testTheResultCacheKeepsTheEffectiveSetOfAMethodWithAContract(): void
    {
        $this->project = $this->project($this->requireZ3(), '');
        $this->analyse();

        $cache = $this->resultCache();
        self::assertTrue(str_contains($cache, 'PhpstanContracts\Solver\SymbolValueExtension'), 'The extension that answers for the value is kept.');
        self::assertSame(1, substr_count($cache, 'platforms:targets'), 'The value is kept.');
        self::assertTrue(str_contains($cache, 'linux,macos,windows'), 'It holds the three systems.');
    }

    public function testTheKeptSetFollowsTheConfiguration(): void
    {
        $this->project = $this->project($this->requireZ3(), "\t\tplatforms:\n\t\t\tmacos: false\n");
        $this->analyse();

        $cache = $this->resultCache();
        self::assertTrue(str_contains($cache, 'platforms:targets'), 'The value is kept.');
        self::assertTrue(str_contains($cache, 'linux,windows'), 'It holds the two systems that are on.');
        self::assertFalse(str_contains($cache, 'linux,macos,windows'), 'It does not hold the system that is off.');
    }

    public function testAProjectWithoutAContractKeepsNoSet(): void
    {
        $this->project = $this->project($this->requireZ3(), '', false);
        $this->analyse();

        self::assertFalse(str_contains($this->resultCache(), 'platforms:targets'), 'A method without a contract depends on no set.');
    }

    private function project(string $z3, string $settings, bool $withContract = true): string
    {
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $project = $temp . DIRECTORY_SEPARATOR . 'phpstan-contracts-platforms-cache-' . bin2hex(random_bytes(6));
        mkdir($project);
        mkdir($project . '/src');

        $method = $withContract ? "    #[Ensures('\$result === \$x')]\n" : '';
        file_put_contents(
            $project . '/src/A.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace PlatformsCache;\n\nuse PhpstanContracts\\Attribute\\Ensures;\n\nfinal class A\n{\n" . $method . "    public static function id(int \$x): int\n    {\n        return \$x;\n    }\n}\n",
        );

        $root = dirname(__DIR__, 2);
        $quote = static fn (string $value): string => "'" . str_replace("'", "''", str_replace('\\', '/', $value)) . "'";
        file_put_contents($project . '/phpstan.neon', implode("\n", [
            'includes:',
            "\t- " . $quote($root . '/extension.neon'),
            'parameters:',
            "\tlevel: 0",
            "\tpaths:",
            "\t\t- src",
            "\ttmpDir: tmp",
            "\tbootstrapFiles:",
            "\t\t- " . $quote($root . '/vendor/autoload.php'),
            "\tcontracts:",
            "\t\tz3Binary: " . $quote($z3),
            "\t\tcacheDirectory: null",
            $settings === '' ? '' : rtrim($settings, "\n"),
            '',
        ]));

        return $project;
    }

    private function analyse(): void
    {
        $phpstan = dirname(__DIR__, 2) . '/vendor/phpstan/phpstan/phpstan.phar';
        if (!is_file($phpstan)) {
            $phpstan = dirname(__DIR__, 2) . '/vendor/bin/phpstan';
        }
        $process = new Process([PHP_BINARY, $phpstan, 'analyse', '-c', 'phpstan.neon', '--error-format=json', '--no-progress'], $this->project, timeout: 600);
        $process->run();

        $report = json_decode($process->getOutput(), true);
        self::assertIsArray($report, sprintf("PHPStan did not print a report (exit %s):\n%s\n%s", $process->getExitCode(), $process->getOutput(), $process->getErrorOutput()));
        self::assertSame([], $report['errors'] ?? [], 'PHPStan reports no general error');
        self::assertSame([], $report['files'] ?? [], 'The method is proven');
    }

    private function resultCache(): string
    {
        $file = $this->project . '/tmp/resultCache.php';
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }

    private static function remove(string $directory): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            assert($item instanceof SplFileInfo);
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}

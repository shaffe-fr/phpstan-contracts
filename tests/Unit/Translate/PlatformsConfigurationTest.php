<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * What PHPStan makes of `contracts.platforms`: the merged value (`dump-parameters` shows it) and the
 * schema, which rejects a bad key or value at startup, before any analysis.
 */
final class PlatformsConfigurationTest extends TestCase
{
    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, bool>}>
     */
    public static function accepted(): iterable
    {
        yield 'nothing set' => ['', ['linux' => true, 'macos' => true, 'windows' => true]];
        yield 'one system turned off' => ["\t\tplatforms:\n\t\t\tmacos: false\n", ['linux' => true, 'macos' => false, 'windows' => true]];
        yield 'two systems turned off' => ["\t\tplatforms:\n\t\t\tlinux: false\n\t\t\twindows: false\n", ['linux' => false, 'macos' => true, 'windows' => false]];
        yield 'every system turned off' => ["\t\tplatforms:\n\t\t\tlinux: false\n\t\t\tmacos: false\n\t\t\twindows: false\n", ['linux' => false, 'macos' => false, 'windows' => false]];
        yield 'an empty list changes nothing' => ["\t\tplatforms: []\n", ['linux' => true, 'macos' => true, 'windows' => true]];
        yield 'an empty map changes nothing' => ["\t\tplatforms: {}\n", ['linux' => true, 'macos' => true, 'windows' => true]];
        yield 'a system turned back on' => ["\t\tplatforms:\n\t\t\twindows: true\n", ['linux' => true, 'macos' => true, 'windows' => true]];
    }

    /**
     * @param array<string, bool> $expected
     */
    #[DataProvider('accepted')]
    public function testTheMergedValue(string $settings, array $expected): void
    {
        $result = $this->dump($settings);

        self::assertSame(0, $result['exitCode'], $result['output']);
        $parameters = json_decode($result['output'], true);
        self::assertIsArray($parameters);
        self::assertIsArray($parameters['contracts']);
        self::assertSame($expected, $parameters['contracts']['platforms']);
    }

    public function testAnIncludedFileIsMergedKeyByKey(): void
    {
        $this->directory = self::temporaryDirectory();
        file_put_contents($this->directory . '/shared.neon', "parameters:\n\tcontracts:\n\t\tplatforms:\n\t\t\twindows: false\n");

        $result = $this->dumpFile("includes:\n\t- " . self::quote(self::extension()) . "\n\t- shared.neon\nparameters:\n\tlevel: 0\n\tcontracts:\n\t\tplatforms:\n\t\t\tmacos: false\n");

        self::assertSame(0, $result['exitCode'], $result['output']);
        $parameters = json_decode($result['output'], true);
        self::assertIsArray($parameters);
        self::assertIsArray($parameters['contracts']);
        self::assertSame(['linux' => true, 'macos' => false, 'windows' => false], $parameters['contracts']['platforms']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejected(): iterable
    {
        yield 'an unknown key' => ["\t\tplatforms:\n\t\t\tmac: false\n", "Unexpected item 'parameters › contracts › platforms › mac'."];
        yield 'a value that is not a boolean' => ["\t\tplatforms:\n\t\t\tlinux: 0\n", "The item 'parameters › contracts › platforms › linux' expects to be bool, 0 given."];
        yield 'a string' => ["\t\tplatforms:\n\t\t\tlinux: 'false'\n", "The item 'parameters › contracts › platforms › linux' expects to be bool, 'false' given."];
        yield 'a list of platforms' => ["\t\tplatforms: [linux, windows]\n", "Unexpected item 'parameters › contracts › platforms › 0'."];
        yield 'a map that replaces the defaults and leaves a key out' => ["\t\tplatforms!:\n\t\t\tlinux: true\n", "The mandatory item 'parameters › contracts › platforms › macos' is missing."];
    }

    #[DataProvider('rejected')]
    public function testABadSettingIsRejectedAtStartup(string $settings, string $message): void
    {
        $result = $this->dump($settings);

        self::assertNotSame(0, $result['exitCode']);
        self::assertStringContainsString('Invalid configuration', $result['output']);
        self::assertStringContainsString($message, $result['output']);
    }

    /**
     * @return array{exitCode: int, output: string}
     */
    private function dump(string $settings): array
    {
        return $this->dumpFile("includes:\n\t- " . self::quote(self::extension()) . "\nparameters:\n\tlevel: 0\n" . ($settings === '' ? '' : "\tcontracts:\n" . $settings));
    }

    /**
     * @return array{exitCode: int, output: string}
     */
    private function dumpFile(string $configuration): array
    {
        if ($this->directory === '') {
            $this->directory = self::temporaryDirectory();
        }
        file_put_contents($this->directory . '/phpstan.neon', $configuration);

        $phpstan = dirname(__DIR__, 3) . '/vendor/phpstan/phpstan/phpstan.phar';
        if (!is_file($phpstan)) {
            $phpstan = dirname(__DIR__, 3) . '/vendor/bin/phpstan';
        }
        $process = new Process([PHP_BINARY, $phpstan, 'dump-parameters', '--json', '--no-interaction', '-c', 'phpstan.neon'], $this->directory, timeout: 120);
        $process->run();

        // PHPStan puts a no-break space on each side of the arrows of a configuration path.
        return ['exitCode' => (int) $process->getExitCode(), 'output' => str_replace("\u{A0}", ' ', $process->getOutput() . $process->getErrorOutput())];
    }

    private static function extension(): string
    {
        return dirname(__DIR__, 3) . '/extension.neon';
    }

    private static function quote(string $path): string
    {
        return "'" . str_replace("'", "''", str_replace('\\', '/', $path)) . "'";
    }

    private static function temporaryDirectory(): string
    {
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $directory = $temp . DIRECTORY_SEPARATOR . 'phpstan-contracts-platforms-' . bin2hex(random_bytes(6));
        mkdir($directory);

        return $directory;
    }
}

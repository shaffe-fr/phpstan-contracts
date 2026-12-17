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
 * Whether PHPStan's own ignores can silence an error that one system alone has, which is what a user asks who
 * knows that the code never runs on macOS. An ignore names an identifier, which names a check and not a
 * system, so it hides a message and narrows no proof. The three forms are run with PHPStan itself, on a project
 * whose method returns `PHP_OS_FAMILY !== 'Darwin'` under `#[Ensures('$result === true')]`, which fails on
 * macOS only:
 *
 * - an inline ignore comment works on the line of the attribute, where the error is reported, and it hides
 *   the error of every system, also one that a later change adds;
 * - on the line of the `return` it hides nothing, and PHPStan reports that it matched nothing;
 * - an `ignoreErrors` entry with a message pattern that names macOS and the systems that prove the contract
 *   stops matching when the failure reaches another system, and PHPStan reports it as unmatched. A loose
 *   pattern that names macOS only does not.
 *
 * The permanent answer is `contracts.platforms` for the whole project, or a `#[Requires]` on one method.
 */
final class PlatformIgnoreTest extends TestCase
{
    use RequiresZ3;

    /** Fails on macOS only. */
    private const MACOS_ONLY = "PHP_OS_FAMILY !== 'Darwin'";

    /** Fails on Linux and on macOS. */
    private const LINUX_AND_MACOS = "PHP_OS_FAMILY === 'Windows'";

    /** Matches the error of macOS alone, whole, hint included. */
    private const ANCHORED = '#^Postcondition .+ can be violated\. Counterexample on macOS: .+ It is proven on Linux and Windows\. If the code never runs on macOS, set contracts\.platforms\.macos to false\.$#';

    private string $project = '';

    protected function tearDown(): void
    {
        if ($this->project !== '' && is_dir($this->project)) {
            self::remove($this->project);
        }
    }

    public function testAnInlineIgnoreOnTheLineOfTheAttributeHidesTheErrorOfEverySystem(): void
    {
        $this->project = $this->project($this->requireZ3(), self::MACOS_ONLY, ' // @phpstan-ignore contracts.ensuresViolated', '', null);

        self::assertSame([], $this->analyse(), 'The error of macOS is hidden, and the ignore is used.');

        // A change makes the contract fail on Linux too: the ignore is still used, so the failure stays hidden.
        $this->write(self::LINUX_AND_MACOS, ' // @phpstan-ignore contracts.ensuresViolated', '');
        self::assertSame([], $this->analyse(), 'The error of Linux and macOS is hidden too.');
    }

    public function testAnInlineIgnoreOnTheLineOfTheReturnHidesNothing(): void
    {
        $this->project = $this->project($this->requireZ3(), self::MACOS_ONLY, '', ' // @phpstan-ignore contracts.ensuresViolated', null);

        $errors = $this->analyse();

        self::assertSame(['contracts.ensuresViolated', 'ignore.unmatchedIdentifier'], array_column($errors, 'identifier'));
        self::assertSame(11, $errors[0]['line'], 'The error is on the line of the attribute.');
        self::assertStringContainsString('Counterexample on macOS: ', $errors[0]['message']);
        self::assertSame(14, $errors[1]['line'], 'The ignore is on the line of the return.');
        self::assertSame('No error with identifier contracts.ensuresViolated is reported on line 14.', $errors[1]['message']);
    }

    public function testAMessagePatternThatNamesTheSystemsStopsMatchingWhenTheFailureSpreads(): void
    {
        $this->project = $this->project($this->requireZ3(), self::MACOS_ONLY, '', '', self::ANCHORED);

        self::assertSame([], $this->analyse(), 'The error of macOS alone matches the pattern.');

        $this->write(self::LINUX_AND_MACOS, '', '');
        $errors = $this->analyse();

        self::assertSame(['contracts.ensuresViolated', 'ignore.unmatched'], array_column($errors, 'identifier'), 'The failure is reported, and the pattern matches nothing.');
        self::assertStringContainsString('Counterexample on Linux: ', $errors[0]['message']);
        self::assertStringContainsString('Counterexample on macOS: ', $errors[0]['message']);
        self::assertStringContainsString('It is proven on Windows.', $errors[0]['message']);
        self::assertStringContainsString('was not matched in reported errors.', $errors[1]['message']);
    }

    public function testAPatternThatNamesMacosOnlyAlsoHidesAFailureThatSpreadsToLinux(): void
    {
        $this->project = $this->project($this->requireZ3(), self::MACOS_ONLY, '', '', '#Counterexample on .*macOS#');

        self::assertSame([], $this->analyse());

        $this->write(self::LINUX_AND_MACOS, '', '');
        self::assertSame([], $this->analyse(), 'The failure of Linux is hidden with the one of macOS, and nothing says the ignore is wider than it was.');
    }

    private function project(string $z3, string $condition, string $attributeComment, string $returnComment, ?string $ignoredPattern): string
    {
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $project = $temp . DIRECTORY_SEPARATOR . 'phpstan-contracts-ignore-' . bin2hex(random_bytes(6));
        mkdir($project);
        mkdir($project . '/src');
        $this->project = $project;
        $this->write($condition, $attributeComment, $returnComment);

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
            "\tparallel:",
            "\t\tmaximumNumberOfProcesses: 1",
            "\tbootstrapFiles:",
            "\t\t- " . $quote($root . '/vendor/autoload.php'),
            "\tcontracts:",
            "\t\tz3Binary: " . $quote($z3),
            "\t\tcacheDirectory: null",
            ...($ignoredPattern === null ? [] : [
                "\tignoreErrors:",
                "\t\t-",
                // A pattern holds backslashes, which are not the separators of a path.
                "\t\t\tmessage: '" . str_replace("'", "''", $ignoredPattern) . "'",
                "\t\t\tidentifier: contracts.ensuresViolated",
            ]),
            '',
        ]));

        return $project;
    }

    /**
     * The class has the attribute on line 11 and the return on line 14, whatever the comments.
     */
    private function write(string $condition, string $attributeComment, string $returnComment): void
    {
        file_put_contents($this->project . '/src/Mac.php', implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace PlatformIgnore;',
            '',
            'use PhpstanContracts\Attribute\Ensures;',
            '',
            'final class Mac',
            '{',
            "    #[Ensures('\$result === true')]" . $attributeComment,
            '    public static function check(): bool',
            '    {',
            '        return ' . $condition . ';' . $returnComment,
            '    }',
            '}',
            '',
        ]));
    }

    /**
     * What PHPStan reports, by line: the errors of the file and the ones about the ignores.
     *
     * @return list<array{identifier: string, line: int, message: string}>
     */
    private function analyse(): array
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

        $errors = [];
        foreach ($report['files'] ?? [] as $details) {
            foreach ($details['messages'] as $message) {
                $errors[] = ['identifier' => (string) ($message['identifier'] ?? ''), 'line' => (int) ($message['line'] ?? 0), 'message' => (string) $message['message']];
            }
        }
        usort($errors, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

        return $errors;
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

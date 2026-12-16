<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Differential;

use PhpstanContracts\Tests\Support\ConstantCorpus\Generator;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\EnumCaseValue;
use PhpstanContracts\Translate\LoadedFiles;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\RefusalRule;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Compares {@see ConstantEvaluator} with the PHP binary that runs the tests, on a corpus generated from
 * the grammar of the evaluator ({@see Generator}), in several configurations of PHP:
 *
 * - A1: an accepted value is the value PHP gives in every configuration, with no diagnostic;
 * - A2: a refusal whose rule says PHP fails (and that is not marked as an over-approximation) is a
 *   failure of PHP in at least one configuration;
 * - A3: an entry PHP evaluates without a diagnostic in every configuration is accepted, or refused by a
 *   rule that does not claim that PHP fails, or by an over-approximation;
 * - A5: no evaluation ends in `host-unexpected`, a failure of the operand rules.
 *
 * This is the empirical half of the argument that what the extension accepts is what PHP does; the
 * structural half is the closed grammar with its refusing default.
 */
#[Group('differential')]
final class ConstantEvaluatorDifferentialTest extends PHPStanTestCase
{
    private const SHARD = 2000;

    private const JOBS = 4;

    private static ?string $corpus = null;

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        $directory = self::corpus();
        // PHPStan's test container finds classes through the autoloaders of the test process, which it
        // runs with the include trapped: the corpus files are located, never executed here.
        /** @var array<string, string> $classmap */
        $classmap = require $directory . '/classmap.php';
        spl_autoload_register(static function (string $class) use ($classmap, $directory): void {
            if (isset($classmap[$class])) {
                require $directory . '/' . $classmap[$class];
            }
        });
        $neon = $directory . '/corpus.neon';
        if (!is_file($neon)) {
            file_put_contents($neon, sprintf("# corpus %s\nparameters:\n\tscanDirectories:\n\t\t- %s\n", basename($directory), str_replace('\\', '/', $directory)));
        }

        return [__DIR__ . '/../../extension.neon', $neon];
    }

    /**
     * The corpus directory, generated when it does not exist yet. Its name is a hash of the generator,
     * the oracle and the fixtures, so an edited generator never reuses a stale corpus.
     */
    private static function corpus(): string
    {
        if (self::$corpus !== null) {
            return self::$corpus;
        }
        $fixtures = __DIR__ . '/../Fixtures/ConstantEvaluation';
        $sources = [__DIR__ . '/../Support/ConstantCorpus/Generator.php', __DIR__ . '/../Support/ConstantCorpus/oracle.php', ...(glob($fixtures . '/*.php') ?: [])];
        sort($sources);
        $hash = hash('sha256', implode("\0", array_map(static fn (string $file): string => (string) file_get_contents($file), $sources)));
        $directory = sys_get_temp_dir() . '/phpstan-contracts-constant-corpus/' . substr($hash, 0, 16);
        if (!is_file($directory . '/entries.json')) {
            [$files, $classes, $entries, $shared] = (new Generator())->generate($fixtures);
            foreach ($files as $relative => $code) {
                $path = $directory . '/' . $relative;
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0777, true);
                }
                file_put_contents($path, $code);
            }
            file_put_contents($directory . '/classmap.php', '<?php return ' . var_export($classes, true) . ';');
            file_put_contents($directory . '/shared.json', json_encode($shared, JSON_THROW_ON_ERROR));
            file_put_contents($directory . '/entries.json', json_encode($entries, JSON_THROW_ON_ERROR));
        }

        return self::$corpus = $directory;
    }

    public function testTheEvaluatorAgreesWithPhp(): void
    {
        $started = microtime(true);
        // The evaluator keeps every member it evaluated, some thirteen thousand here.
        ini_set('memory_limit', '2G');
        $directory = self::corpus();
        /** @var list<array{id: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, fixture?: bool}> $entries */
        $entries = json_decode((string) file_get_contents($directory . '/entries.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $shared */
        $shared = json_decode((string) file_get_contents($directory . '/shared.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, string> $classmap */
        $classmap = require $directory . '/classmap.php';

        $configurations = self::configurations();
        $outcomes = [];
        foreach ($configurations as $name => [$mode, $flags]) {
            $outcomes[$name] = $this->runPhp($directory, $entries, $shared, $classmap, $mode, $flags);
        }
        $phpTime = microtime(true) - $started;

        $evaluator = self::getContainer()->getByType(ConstantEvaluator::class);
        $failures = [];
        $accepted = 0;
        $rules = [];
        foreach ($entries as $index => $entry) {
            [$value, $refusal] = $this->evaluate($evaluator, $entry);
            $php = array_map(static fn (array $outcome): string => $outcome[$index] ?? 'missing', $outcomes);
            $allOk = array_filter($php, static fn (string $outcome): bool => !str_starts_with($outcome, 'ok ')) === [];
            $label = sprintf('%s (%s::%s)', $entry['id'], $entry['class'], $entry['member']);
            if ($refusal === null) {
                $accepted++;
                $expected = 'ok ' . PhpValues::canonical($value);
                foreach ($php as $configuration => $outcome) {
                    if ($outcome !== $expected) {
                        $failures[] = sprintf('A1 %s: accepted as %s, PHP %s gives %s', $label, $expected, $configuration, self::short($outcome));
                    }
                }
                continue;
            }
            $rules[$refusal->rule->value] = ($rules[$refusal->rule->value] ?? 0) + 1;
            if ($refusal->rule === RefusalRule::HostUnexpected) {
                $failures[] = sprintf('A5 %s: %s', $label, $refusal->getMessage());
                continue;
            }
            $flagged = $refusal->escalated || $refusal->overApproximated;
            if (!$flagged && $refusal->rule->phpFails(PHP_VERSION_ID) && $allOk) {
                $failures[] = sprintf('A2 %s: refused with %s, which says PHP fails, but PHP gives %s: %s', $label, $refusal->rule->value, self::short((string) reset($php)), $refusal->getMessage());
            }
        }

        $summary = sprintf(
            "%d entries, %d accepted, configurations %s; PHP %.1fs, evaluator %.1fs; refusals: %s",
            count($entries),
            $accepted,
            implode(', ', array_keys($configurations)),
            $phpTime,
            microtime(true) - $started - $phpTime,
            json_encode($rules),
        );
        fwrite(STDERR, "\n" . $summary . "\n");
        if ($failures !== []) {
            file_put_contents($directory . '/failures.txt', implode("\n", $failures));
            fwrite(STDERR, 'Every disagreement: ' . $directory . "/failures.txt\n");
        }
        self::assertSame([], array_slice($failures, 0, 60), $summary . "\n" . count($failures) . ' disagreements.');
        foreach ([RefusalRule::DeclaredType, RefusalRule::MissingKey, RefusalRule::FloatToString, RefusalRule::NanArrayIdentity, RefusalRule::BackingType, RefusalRule::InvalidEscape, RefusalRule::IllegalKeyArray, RefusalRule::NextElementOccupied, RefusalRule::LinkError] as $rule) {
            self::assertArrayHasKey($rule->value, $rules, sprintf('The corpus reaches the rule %s.', $rule->value));
        }
        self::assertGreaterThan(3000, $accepted, 'The corpus accepts a large part of the grammar.');
    }

    /**
     * @param array{id: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, fixture?: bool} $entry
     * @return array{mixed, ?ConstantRefusal}
     */
    private function evaluate(ConstantEvaluator $evaluator, array $entry): array
    {
        $none = LoadedFiles::none();
        try {
            $value = match ($entry['kind']) {
                'const' => $evaluator->classConstant($entry['class'], $entry['member'], $none),
                'from' => self::tryFrom($evaluator, $entry['class'], $entry['arg'] ?? 0, $none),
                'new' => self::instantiate($evaluator, $entry['class'], $entry['props'] ?? [], $none),
                default => throw new RuntimeException('Unknown entry kind ' . $entry['kind']),
            };

            return [$value, null];
        } catch (ConstantRefusal $refusal) {
            return [null, $refusal];
        }
    }

    private static function tryFrom(ConstantEvaluator $evaluator, string $enum, int|string $value, LoadedFiles $loaded): ?EnumCaseValue
    {
        $cases = $evaluator->enum($enum);
        $evaluator->enumUse($enum, $loaded);
        foreach ($cases as $case => $backing) {
            if ($backing === $value) {
                return new EnumCaseValue($enum, (string) $case);
            }
        }

        return null;
    }

    /**
     * @param list<string> $properties
     * @return array<string, mixed>
     */
    private static function instantiate(ConstantEvaluator $evaluator, string $class, array $properties, LoadedFiles $loaded): array
    {
        $evaluator->instantiation($class, $loaded);
        $values = [];
        foreach ($properties as $property) {
            $values[$property] = $evaluator->memoized($class, 'prop', $property);
        }

        return $values;
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    private static function configurations(): array
    {
        $configurations = [
            'lazy' => ['lazy', []],
            'loaded' => ['loaded', []],
            'precision' => ['lazy', ['-d', 'precision=17', '-d', 'serialize_precision=17']],
        ];
        $probe = new Process([PHP_BINARY, '-n', '-d', 'opcache.enable_cli=1', '-r', 'echo (int) (function_exists("opcache_get_status") && opcache_get_status() !== false);']);
        $probe->run();
        if (trim($probe->getOutput()) === '1' && $probe->getErrorOutput() === '') {
            $configurations['opcache'] = ['loaded', ['-d', 'opcache.enable_cli=1']];
        } else {
            $probe = new Process([PHP_BINARY, '-n', '-d', 'zend_extension=opcache', '-d', 'opcache.enable_cli=1', '-r', 'echo (int) (function_exists("opcache_get_status") && opcache_get_status() !== false);']);
            $probe->run();
            if (trim($probe->getOutput()) === '1' && $probe->getErrorOutput() === '') {
                $configurations['opcache'] = ['loaded', ['-d', 'zend_extension=opcache', '-d', 'opcache.enable_cli=1']];
            } else {
                fwrite(STDERR, "\nOPcache is not available to php -n: the opcache configuration is skipped.\n");
            }
        }

        return $configurations;
    }

    /**
     * Each entry's outcome in one configuration. A shared file is first compiled alone: a diagnostic
     * there is charged to every entry of the file. A fixture entry runs in a process of its own, since
     * its file can stop PHP or run code when it is included.
     *
     * @param list<array{id: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, fixture?: bool}> $entries
     * @param list<string> $shared
     * @param array<string, string> $classmap
     * @param list<string> $flags
     * @return array<int, string>
     */
    private function runPhp(string $directory, array $entries, array $shared, array $classmap, string $mode, array $flags): array
    {
        $outcomes = [];
        $sharedClasses = [];
        foreach ($classmap as $class => $file) {
            if (in_array($file, $shared, true)) {
                $sharedClasses[$class] = $file;
            }
        }
        $compileEntries = [];
        foreach (array_keys($sharedClasses) as $class) {
            $compileEntries[] = ['id' => 'compile', 'kind' => 'compile', 'class' => $class, 'member' => ''];
        }
        $broken = [];
        foreach ($this->runShards($directory, $compileEntries, $mode, $flags, 1) as $index => $outcome) {
            if ($outcome !== 'ok i:0') {
                $broken[$compileEntries[$index]['class']] = $outcome;
            }
        }

        // Shared classes in large shards; programs with files of their own, which can stop PHP, in small
        // ones; the fixture files, which can run code when they are included, one per process.
        $groups = [[], [], []];
        foreach ($entries as $index => $entry) {
            if (isset($broken[$entry['class']])) {
                $outcomes[$index] = 'compile ' . $broken[$entry['class']];
            } elseif ($entry['fixture'] ?? false) {
                $groups[2][$index] = $entry;
            } elseif (isset($sharedClasses[$entry['class']])) {
                $groups[0][$index] = $entry;
            } else {
                $groups[1][$index] = $entry;
            }
        }
        foreach ([self::SHARD, 40, 1] as $group => $size) {
            $positions = array_keys($groups[$group]);
            foreach ($this->runShards($directory, array_values($groups[$group]), $mode, $flags, $size) as $position => $outcome) {
                $outcomes[$positions[$position]] = $outcome;
            }
        }

        return $outcomes;
    }

    /**
     * Runs the entries in processes of $size entries, up to {@see JOBS} at once. A fatal error ends a
     * process: the shard runs again from its start without the entries that stopped it.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<string> $flags
     * @param positive-int $size
     * @return array<int, string> position in $entries => outcome
     */
    private function runShards(string $directory, array $entries, string $mode, array $flags, int $size): array
    {
        $outcomes = [];
        $pending = [];
        foreach (array_chunk($entries, $size, true) as $chunk) {
            $file = (string) tempnam(sys_get_temp_dir(), 'dc');
            file_put_contents($file, json_encode(array_values($chunk), JSON_THROW_ON_ERROR));
            $pending[] = [$file, (int) array_key_first($chunk), []];
        }
        $running = [];
        while ($pending !== [] || $running !== []) {
            while (count($running) < self::JOBS && $pending !== []) {
                [$file, $first, $skip] = array_shift($pending);
                $process = new Process([PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'memory_limit=512M', ...$flags, __DIR__ . '/../Support/ConstantCorpus/oracle.php', $directory, $file, '0', $mode, implode(',', $skip)]);
                $process->setTimeout(600);
                $process->start();
                $running[] = [$process, $file, $first, $skip];
            }
            foreach ($running as $key => [$process, $file, $first, $skip]) {
                if ($process->isRunning()) {
                    continue;
                }
                unset($running[$key]);
                $fatal = null;
                $lines = [];
                foreach (explode("\n", trim($process->getOutput())) as $line) {
                    if ($line === '') {
                        continue;
                    }
                    if (preg_match('/^(\d+) (ok|diag|throw|fatal)(?: (.*))?$/', $line, $match) !== 1) {
                        throw new RuntimeException(sprintf("Harness failure: unexpected oracle output %s\n%s", $line, $process->getErrorOutput()));
                    }
                    $lines[(int) $match[1]] = rtrim($match[2] . ' ' . ($match[3] ?? ''));
                    if ($match[2] === 'fatal') {
                        $fatal = (int) $match[1];
                    }
                }
                foreach ($lines as $index => $outcome) {
                    if ($fatal === null && str_starts_with($outcome, 'ok ') && $process->getErrorOutput() !== '') {
                        $outcome = 'diag stderr ' . substr($process->getErrorOutput(), 0, 100);
                    }
                    $outcomes[$first + $index] = $outcome;
                }
                if ($fatal !== null) {
                    $pending[] = [$file, $first, [...$skip, $fatal]];
                } else {
                    @unlink($file);
                }
            }
            usleep(10_000);
        }

        return $outcomes;
    }

    private static function short(string $outcome): string
    {
        if (preg_match('/^(diag|fatal) (.+)$/', $outcome, $match) === 1) {
            $decoded = base64_decode($match[2], true);

            return $match[1] . ' ' . substr($decoded === false ? $match[2] : $decoded, 0, 160);
        }

        return substr($outcome, 0, 200);
    }
}

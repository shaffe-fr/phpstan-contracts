<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Differential;

use Composer\InstalledVersions;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpstanContracts\Tests\Support\ConstantCorpus\Generator;
use PhpstanContracts\Tests\Support\HostPlatform;
use PhpstanContracts\Tests\Support\MalformedUnicodeEscape;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\DeclaredType;
use PhpstanContracts\Translate\EnumCaseValue;
use PhpstanContracts\Translate\EvaluationScope;
use PhpstanContracts\Translate\FileCheck;
use PhpstanContracts\Translate\InitializerInterpreter;
use PhpstanContracts\Translate\LoadedFiles;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\RefusalRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Compares {@see ConstantEvaluator} with the PHP binary that runs the tests, on a corpus generated from
 * the grammar of the evaluator ({@see Generator}), in several configurations of PHP:
 *
 * An entry is evaluated as the encoding of the job's platform evaluates it (the platform whose PHP_OS_FAMILY is the
 * job's), and, when that reads a constant modelled per platform, as the encodings of the two other platforms do.
 * A1 to A3 and A8 meet the PHP binary of the job, so they compare the outcome of the job's platform only, and
 * skip the entries that read a platform value on a system that is not modelled.
 *
 * - A1: an accepted value is the value PHP gives in every configuration, with no diagnostic;
 * - A2: a refusal whose rule says PHP fails (and that is not marked as an over-approximation) is a
 *   failure of PHP in at least one configuration; so is a `link-error` refusal of a class-like the
 *   corpus marks as one PHP rejects;
 * - A3: an entry PHP evaluates without a diagnostic in every configuration is accepted, or refused by a
 *   rule that does not claim that PHP fails, or by an over-approximation;
 * - A4: every production of the interpreter, every refusal rule, every check of the file check with its
 *   contexts and the reasons of check 10, and every form of the declaration order is reached;
 * - A5: no evaluation ends in `host-unexpected`, a failure of the operand rules;
 * - A6: the evaluator's outcomes on P1 to P6 are those of `tests/Fixtures/ConstantCorpus/golden.txt`,
 *   regenerated with `CONTRACTS_UPDATE_CONSTANT_GOLDEN=1` on one PHP version and checked on the others; an entry
 *   that reads a platform value has one line per platform (`<id>@linux`, `<id>@macos`, `<id>@windows`), so the
 *   file is the same on every system;
 * - A7: every node class the syntax pass of the file check accepts in a constant expression has, in every
 *   context of {@see Generator::SYNTAX_TEMPLATES}, an entry the evaluator accepts, so A1 compared that
 *   acceptance with PHP's compiler in every configuration; and every condition under which the syntax
 *   pass refuses a node was reached;
 * - A8: a refusal of the file check that says PHP fails (its rule says so, and neither it nor what it
 *   wraps is an escalation or an over-approximation) is a failure of PHP in at least one configuration:
 *   the file wrapper is always flagged, so A2 alone never checks what the file check claims about PHP.
 *   Checks 1 and 2 are exempt ({@see CONDITIONAL_FILE_RULES}).
 *
 * This is the empirical half of the argument that what the extension accepts is what PHP does; the
 * structural half is the closed grammar with its refusing default.
 */
#[Group('differential')]
final class ConstantEvaluatorDifferentialTest extends PHPStanTestCase
{
    private const SHARD = 2000;

    /** The most oracle processes at once, unless `CONTRACTS_CONSTANT_ORACLE_JOBS` says otherwise; at least 4. */
    private const MAX_JOBS = 8;

    /** How many times a task is run again after PHP crashed with no marker to charge the crash to. */
    private const SILENT_CRASH_RETRIES = 3;

    private const GOLDEN = __DIR__ . '/../Fixtures/ConstantCorpus/golden.txt';

    /** The productions the interpreter evaluates: A4 asserts that each is reached. */
    private const INTERPRETED = [
        Scalar\Int_::class, Scalar\Float_::class, Scalar\String_::class, Expr\ConstFetch::class, Expr\ClassConstFetch::class,
        Expr\PropertyFetch::class, Expr\Array_::class, Expr\ArrayDimFetch::class, Expr\UnaryMinus::class, Expr\UnaryPlus::class,
        Expr\BitwiseNot::class, Expr\BooleanNot::class, Expr\Ternary::class, 'short-ternary', 'isset-dim', 'platform-constant',
        ...InitializerInterpreter::BINARY_OPERATORS,
    ];

    /**
     * The conditions of the syntax pass that no entry can reach: PHPStan finds no class of a file that
     * writes `\self`, `\parent`, `\static` or `namespace\self` before `::`, so every read of a class of
     * such a file is refused as unresolved before the file check runs. InitializerInterpreterTest pins them.
     */
    private const UNREACHED_SYNTAX_REFUSALS = ['prefixed-special'];

    /** The contexts of {@see Generator::SYNTAX_TEMPLATES} that hold class members, where PHP rejects `new`. */
    private const MEMBER_CONTEXTS = ['member', 'member-parent', 'sibling', 'interface', 'enum', 'trait', 'property'];

    /** The rules no corpus entry can reach: they have their own unit tests, or guard a state no program creates. */
    private const UNREACHED_RULES = [RefusalRule::HostUnexpected, RefusalRule::Budget, RefusalRule::FileUnreadable, RefusalRule::CaseList];

    /**
     * The rules of checks 1 and 2 of the file check, exempt from A8: they fail a file where PHP may compute
     * a key, a spread or a typed value while it compiles, which depends on the load order and, for a case
     * value, on the version, and their messages say "when it computes ... while compiling"; a case value
     * that does not fit fails every load of its enum.
     */
    private const CONDITIONAL_FILE_RULES = [RefusalRule::IllegalKeyArray, RefusalRule::SpreadOperand, RefusalRule::DeclaredType, RefusalRule::BackingType, RefusalRule::DuplicateCase];

    /** The rules the file check raises and handles itself, so that no entry ends with them. */
    private const FILE_CHECK_RULES = [RefusalRule::TraitScope];

    /** A text of each reason of check 10 (conditions 1 to 7, rule M), of the declaration order and of the wrappers. */
    private const MESSAGES = [
        'condition 1, not a trait' => 'which is not a trait',
        'condition 1, adaptations' => 'adapts its traits',
        'condition 2, two traits' => 'gets the method m() from both',
        'condition 2, parent and interface' => 'inherits the method m()',
        'condition 3, trait property' => 'which declares the property',
        'condition 3, forbidden magic method' => 'which declares the magic method',
        'condition 3, other magic method' => 'which declares the method __helper()',
        'condition 4, readonly class' => 'is a readonly class and uses the trait',
        'condition 5, interface twice' => 'names the interface',
        'condition 5, enum interface' => 'which every enum implements already',
        'condition 6, built-in interface' => 'an interface built into PHP or an extension',
        'condition 6, UnitEnum' => 'implements UnitEnum but is not an enum',
        'condition 6, Traversable' => 'implements Traversable without Iterator or IteratorAggregate',
        'condition 6, Throwable' => 'implements Throwable without extending Exception or Error',
        'condition 7, hook' => 'with a hook',
        'condition 7, asymmetric visibility' => 'with asymmetric visibility',
        'declaration order, later in the file' => 'which is declared later in the same file',
        'declaration order, cycle of files' => 'needs this file again',
        'unresolved need' => 'which cannot be resolved, so PHP throws a "not found" Error while it includes the file',
        'include wrapper' => 'runs when PHP includes the file, and is refused',
        'file check wrapper' => 'PHP compiles the whole file that declares',
        'enum load wrapper' => 'evaluates all its cases and constants when one is read',
        'qualified name of a built-in constant' => 'which is not the built-in constant',
        'family: the system PHP was compiled on' => 'the name of the system PHP was compiled on',
        'family: how PHP is started' => 'depends on how PHP is started',
        'family: the PHP version' => 'depends on the PHP version',
        'family: the build' => 'depends on how PHP was built',
        'a name no constant has' => 'but no constant of that name is known',
    ];

    private static ?string $corpus = null;

    /** @var array{int, int} processes started, and of them the restarts after a fatal error */
    private array $processes = [0, 0];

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
        // PHPStan finds the global constants a test may read among those the process has defined, as the
        // `files` of Composer's autoloader define the fixtures' ones.
        require_once $directory . '/lazy/globals.php';
        $neon = $directory . '/corpus.neon';
        if (!is_file($neon)) {
            file_put_contents($neon, sprintf("# corpus %s\nparameters:\n\tscanDirectories:\n\t\t- %s\n", basename($directory), str_replace('\\', '/', $directory)));
        }

        return [__DIR__ . '/../../extension.neon', $neon];
    }

    /**
     * The corpus directory, generated when it does not exist yet. Its name is a hash of the generator,
     * the oracle, the fixtures, the php-parser the generator reads them with, the seed and the size, so an
     * edited generator or another parser never reuses a stale corpus.
     */
    private static function corpus(): string
    {
        if (self::$corpus !== null) {
            return self::$corpus;
        }
        [$seed, $size] = self::sampling();
        $fixtures = __DIR__ . '/../Fixtures/ConstantEvaluation';
        $sources = [__DIR__ . '/../Support/ConstantCorpus/Generator.php', __DIR__ . '/../Support/ConstantCorpus/oracle.php', __DIR__ . '/../Support/MalformedUnicodeEscape.php', ...(glob($fixtures . '/*.php') ?: [])];
        sort($sources);
        $parser = (string) InstalledVersions::getPrettyVersion('nikic/php-parser');
        $hash = hash('sha256', implode("\0", [...array_map(static fn (string $file): string => (string) file_get_contents($file), $sources), $parser, (string) $seed, (string) $size]));
        $directory = sys_get_temp_dir() . '/phpstan-contracts-constant-corpus/' . substr($hash, 0, 16);
        if (!is_file($directory . '/entries.json')) {
            [$files, $classes, $entries, $shared] = (new Generator($seed, $size))->generate($fixtures);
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

    /**
     * @return array{int, int} the seed and the number of random programs (P7)
     */
    private static function sampling(): array
    {
        $seed = getenv('CONTRACTS_CONSTANT_CORPUS_SEED');
        $size = getenv('CONTRACTS_CONSTANT_CORPUS_SIZE');

        return [
            is_string($seed) && $seed !== '' ? (int) $seed : Generator::DEFAULT_SEED,
            is_string($size) && $size !== '' ? (int) $size : Generator::DEFAULT_RANDOM_PROGRAMS,
        ];
    }

    protected function setUp(): void
    {
        // The evaluator keeps every member it evaluated, some twenty thousand here. The limit is raised before
        // the parent builds the container of this class: the containers of the test classes that ran before
        // are still in memory, and the build alone can pass the default limit.
        ini_set('memory_limit', '3G');
        parent::setUp();
    }

    public function testTheEvaluatorAgreesWithPhp(): void
    {
        $started = microtime(true);
        $directory = self::corpus();
        [$seed, $size] = self::sampling();
        /** @var list<array{id: string, family: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, fixture?: bool, preload?: list<string>, link?: bool, syntax?: array{string, string}}> $entries */
        $entries = json_decode((string) file_get_contents($directory . '/entries.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $shared */
        $shared = json_decode((string) file_get_contents($directory . '/shared.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, string> $classmap */
        $classmap = require $directory . '/classmap.php';

        $configurations = self::configurations();
        $outcomes = $this->runPhp($directory, $entries, $shared, $classmap, $configurations);
        $dump = [];
        foreach ($entries as $index => $entry) {
            $dump[] = $entry['id'] . "\t" . implode("\t", array_map(static fn (array $outcome): string => self::short($outcome[$index] ?? 'missing'), $outcomes));
        }
        file_put_contents($directory . '/php-outcomes.txt', implode("\n", $dump));
        $phpTime = microtime(true) - $started;

        InitializerInterpreter::$coverage = [];
        ConstantEvaluator::$coverage = [];
        FileCheck::$coverage = [];
        $evaluator = self::getContainer()->getByType(ConstantEvaluator::class);
        $reflection = self::getContainer()->getByType(ReflectionProvider::class);
        $failures = [];
        $accepted = 0;
        $rules = [];
        $messages = [];
        $golden = [];
        $validated = [];
        $lookups = self::getContainer()->getByType(Lookups::class);
        // The PHP binary of the job runs on the job's system, so only that platform's outcome meets it.
        $host = HostPlatform::current();
        $readsPlatform = 0;
        foreach ($entries as $index => $entry) {
            $label = sprintf('%s (%s::%s, seed %d, size %d)', $entry['id'], $entry['class'], $entry['member'], $seed, $size);
            [$perPlatform, $platformDependent] = $this->evaluateOnPlatforms($lookups, $evaluator, $reflection, $entry, $host ?? Platform::Linux);
            [$expected, $refusal] = $perPlatform[($host ?? Platform::Linux)->value];
            if (in_array($entry['family'], Generator::GOLDEN_FAMILIES, true)) {
                foreach ($perPlatform as $platform => [$platformExpected, $platformRefusal]) {
                    $golden[] = $entry['id'] . ($platformDependent ? '@' . $platform : '') . ' ' . ($platformRefusal === null ? $platformExpected : 'refused ' . $platformRefusal->rule->value);
                }
            }
            foreach ($perPlatform as [, $platformRefusal]) {
                if ($platformRefusal?->rule === RefusalRule::HostUnexpected) {
                    $failures[] = sprintf('A5 %s: %s', $label, $platformRefusal->getMessage());
                }
            }
            if ($platformDependent) {
                $readsPlatform++;
                if ($host === null) {
                    continue;
                }
            }
            $php = [];
            foreach ($outcomes as $configuration => $outcome) {
                $php[$configuration] = $outcome[$index] ?? throw new RuntimeException(sprintf('Harness failure: the oracle printed no line for entry %s in %s.', $entry['id'], $configuration));
            }
            $allOk = array_filter($php, static fn (string $outcome): bool => !str_starts_with($outcome, 'ok ')) === [];
            if ($refusal === null) {
                $accepted++;
                $agrees = true;
                foreach ($php as $configuration => $outcome) {
                    if ($expected === 'ok *' ? !str_starts_with($outcome, 'ok ') : $outcome !== $expected) {
                        $failures[] = sprintf('A1 %s: accepted as %s, PHP %s gives %s', $label, $expected, $configuration, self::short($outcome));
                        $agrees = false;
                    }
                }
                if ($agrees && isset($entry['syntax'])) {
                    $validated[$entry['syntax'][0]][$entry['syntax'][1]] = true;
                }
                continue;
            }
            $rules[$refusal->rule->value] = ($rules[$refusal->rule->value] ?? 0) + 1;
            $messages[] = $refusal->getMessage();
            if ($refusal->rule === RefusalRule::HostUnexpected) {
                // Reported by A5 above, for every platform.
                continue;
            }
            $flagged = $refusal->escalated || $refusal->overApproximated;
            if (!$flagged && $refusal->rule->phpFails(PHP_VERSION_ID) && $allOk) {
                $failures[] = sprintf('A2 %s: refused with %s, which says PHP fails, but PHP gives %s: %s', $label, $refusal->rule->value, self::short((string) reset($php)), $refusal->getMessage());
            }
            if (($entry['link'] ?? false) && $refusal->rule === RefusalRule::LinkError && $allOk) {
                $failures[] = sprintf('A2 %s: refused with link-error, which says PHP rejects the declaration, but PHP gives %s: %s', $label, self::short((string) reset($php)), $refusal->getMessage());
            }
            $claim = self::fileClaim($refusal);
            if ($claim !== null && $claim->rule->phpFails(PHP_VERSION_ID) && !in_array($claim->rule, self::CONDITIONAL_FILE_RULES, true) && $allOk) {
                $failures[] = sprintf('A8 %s: the file check refused with %s, which says PHP fails there, but PHP gives %s: %s', $label, $claim->rule->value, self::short((string) reset($php)), $refusal->getMessage());
            }
        }
        $evaluatorTime = microtime(true) - $started - $phpTime;

        $failures = [...$failures, ...self::coverageGaps($rules, $messages), ...self::syntaxGaps($validated), ...self::goldenDifferences($golden)];
        $summary = sprintf(
            "%d entries, %d accepted, %d evaluated on each platform (compared with PHP on %s), configurations %s; PHP %.1fs (%d processes, %d after a fatal error), evaluator %.1fs; refusals: %s",
            count($entries),
            $accepted,
            $readsPlatform,
            $host?->label() ?? 'no platform of this system',
            implode(', ', array_keys($configurations)),
            $phpTime,
            $this->processes[0],
            $this->processes[1],
            $evaluatorTime,
            json_encode($rules),
        );
        fwrite(STDERR, "\n" . $summary . "\n");
        if ($failures !== []) {
            file_put_contents($directory . '/failures.txt', implode("\n", $failures));
            fwrite(STDERR, 'Every disagreement: ' . $directory . "/failures.txt\n");
        }
        self::assertSame([], array_slice($failures, 0, 60), $summary . "\n" . count($failures) . ' disagreements.');
        self::assertGreaterThan(6000, $accepted, 'The corpus accepts a large part of the grammar.');
    }

    /**
     * The refusal of the file check inside the file wrapper of an entry's refusal, when it claims what PHP
     * does: neither it nor anything it wraps escalates or over-approximates (those flags carry outwards).
     */
    private static function fileClaim(ConstantRefusal $refusal): ?ConstantRefusal
    {
        $inner = $refusal->wrapped;
        if (!str_starts_with($refusal->getMessage(), self::MESSAGES['file check wrapper']) || $inner === null || str_starts_with($inner->getMessage(), self::MESSAGES['file check wrapper'])) {
            return null;
        }

        return $inner->escalated || $inner->overApproximated ? null : $inner;
    }

    /**
     * A4: what the corpus did not reach.
     *
     * @param array<string, int> $rules the rules of the entries' refusals
     * @param list<string> $messages the messages of the entries' refusals
     * @return list<string>
     */
    private static function coverageGaps(array $rules, array $messages): array
    {
        $gaps = [];
        foreach (self::INTERPRETED as $production) {
            if (!isset(InitializerInterpreter::$coverage[$production])) {
                $gaps[] = 'A4: the interpreter never evaluates ' . $production;
            }
        }
        foreach (RefusalRule::cases() as $rule) {
            if (in_array($rule, self::UNREACHED_RULES, true)) {
                continue;
            }
            // A parser that rejects "\u{zz}" leaves no class of such a file to PHPStan: see goldenDifferences().
            if ($rule === RefusalRule::InvalidEscape && MalformedUnicodeEscape::parserRejects()) {
                continue;
            }
            $reached = in_array($rule, self::FILE_CHECK_RULES, true) ? isset(FileCheck::$coverage['rule:' . $rule->value]) : isset($rules[$rule->value]);
            if (!$reached) {
                $gaps[] = 'A4: no entry is refused with the rule ' . $rule->value;
            }
        }
        foreach ([...array_map(static fn (int $n): string => 'check' . $n, range(1, 12)), 'C1', 'C2', 'C3', 'C5', 'declare-strict-types', 'declare-other'] as $check) {
            if (!isset(FileCheck::$coverage[$check])) {
                $gaps[] = 'A4: the file check never runs ' . $check;
            }
        }
        foreach (self::MESSAGES as $what => $text) {
            if (array_filter($messages, static fn (string $message): bool => str_contains($message, $text)) === []) {
                $gaps[] = sprintf('A4: no refusal gives the reason "%s" (%s)', $text, $what);
            }
        }

        return $gaps;
    }

    /**
     * A7: the syntax pass against PHP's compiler. A production the interpreter does not evaluate is not
     * required in the global context: the file check evaluates a global constant when PHP includes the
     * file (check 4), so it refuses that file whatever the syntax pass says. `new` is not required where
     * PHP rejects it, in class members.
     *
     * @param array<string, array<string, true>> $validated production => context => an accepted entry PHP agreed with
     * @return list<string>
     */
    private static function syntaxGaps(array $validated): array
    {
        $gaps = [];
        foreach (InitializerInterpreter::SYNTAX_PRODUCTIONS as $production) {
            foreach (array_keys(Generator::SYNTAX_TEMPLATES) as $context) {
                $exempt = ($context === 'global' && !in_array($production, self::INTERPRETED, true))
                    || ($production === Expr\New_::class && in_array($context, self::MEMBER_CONTEXTS, true));
                if (!$exempt && !isset($validated[$production][$context])) {
                    $gaps[] = sprintf('A7: no accepted entry puts %s in the %s context, so its acceptance by the syntax pass there never met PHP\'s compiler', $production, $context);
                }
            }
        }
        foreach (array_diff(InitializerInterpreter::SYNTAX_REFUSALS, self::UNREACHED_SYNTAX_REFUSALS) as $condition) {
            if (!isset(InitializerInterpreter::$coverage['syntax-refused:' . $condition])) {
                $gaps[] = 'A7: the syntax pass never refuses a node for the condition ' . $condition;
            }
        }

        return $gaps;
    }

    /**
     * A6: the outcomes of P1 to P6 against the golden file, or a new golden file when asked for.
     *
     * @param list<string> $golden
     * @return list<string>
     */
    private static function goldenDifferences(array $golden): array
    {
        $text = implode("\n", $golden) . "\n";
        if (getenv('CONTRACTS_UPDATE_CONSTANT_GOLDEN') === '1') {
            if (!is_dir(dirname(self::GOLDEN))) {
                mkdir(dirname(self::GOLDEN), 0777, true);
            }
            file_put_contents(self::GOLDEN, $text);

            return [];
        }
        if (!is_file(self::GOLDEN)) {
            return ['A6: tests/Fixtures/ConstantCorpus/golden.txt is missing; generate it with CONTRACTS_UPDATE_CONSTANT_GOLDEN=1'];
        }
        if ([Generator::DEFAULT_SEED, Generator::DEFAULT_RANDOM_PROGRAMS] !== self::sampling()) {
            // P1 to P6 do not depend on the size, but P1n and P2-3 depend on the seed.
            return [];
        }
        $expected = [];
        foreach (explode("\n", trim((string) file_get_contents(self::GOLDEN))) as $line) {
            [$id, $outcome] = explode(' ', $line, 2) + [1 => ''];
            $expected[$id] = $outcome;
        }
        $differences = [];
        foreach ($golden as $line) {
            [$id, $outcome] = explode(' ', $line, 2);
            if (!array_key_exists($id, $expected)) {
                $differences[] = sprintf('A6 %s: %s, not in the golden file (regenerate it with CONTRACTS_UPDATE_CONSTANT_GOLDEN=1 after a change of the corpus)', $id, self::short($outcome));
            } elseif ($expected[$id] !== $outcome && !self::refusedByTheParser($expected[$id], $outcome)) {
                $differences[] = sprintf('A6 %s: %s on this PHP, %s in the golden file', $id, self::short($outcome), self::short($expected[$id]));
            }
            unset($expected[$id]);
        }
        foreach (array_keys($expected) as $id) {
            $differences[] = sprintf('A6 %s: in the golden file, not in the corpus', $id);
        }

        return $differences;
    }

    /**
     * The golden file is written with php-parser 5.9.0, which reads "\u{zz}" and leaves the refusal to the
     * extension. php-parser 5.10.0 rejects such a file, so PHPStan knows none of its classes and the entry
     * is refused as unresolved instead: still a refusal, never an acceptance.
     */
    private static function refusedByTheParser(string $golden, string $outcome): bool
    {
        return MalformedUnicodeEscape::parserRejects()
            && $golden === 'refused ' . RefusalRule::InvalidEscape->value
            && $outcome === 'refused ' . RefusalRule::Unresolved->value;
    }

    /**
     * The entry's outcome on the platform of the job, as the encoding of that platform computes it, and,
     * when that read a platform value, on the two other platforms: whether an evaluation reads one does not
     * depend on the platform, so the same entries are evaluated three times on every job.
     *
     * @param array{id: string, family: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, fixture?: bool} $entry
     * @return array{non-empty-array<string, array{string, ?ConstantRefusal}>, bool} platform id => outcome, in canonical order when there are three; whether a platform value was read
     */
    private function evaluateOnPlatforms(Lookups $lookups, ConstantEvaluator $evaluator, ReflectionProvider $reflection, array $entry, Platform $first): array
    {
        $on = fn (Platform $platform): array => $lookups->capture(fn (): array => $lookups->onPlatform($platform, fn (): array => $this->evaluate($evaluator, $reflection, $entry)));
        [$outcome, $read] = $on($first);
        if (!$read->readsPlatform()) {
            return [[$first->value => $outcome], false];
        }
        $outcomes = [];
        foreach (Platform::cases() as $platform) {
            if ($platform === $first) {
                $outcomes[$platform->value] = $outcome;
                continue;
            }
            [$outcomes[$platform->value], $other] = $on($platform);
            if (!$other->readsPlatform()) {
                throw new RuntimeException(sprintf('Harness failure: entry %s reads a platform value on %s and none on %s.', $entry['id'], $first->label(), $platform->label()));
            }
        }

        return [$outcomes, true];
    }

    /**
     * The outcome the evaluator predicts for an entry: `ok {canonical}`, `ok *` when only success is
     * predicted, `throw {class}`, or a refusal.
     *
     * @param array{id: string, family: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, fixture?: bool} $entry
     * @return array{string, ?ConstantRefusal}
     */
    private function evaluate(ConstantEvaluator $evaluator, ReflectionProvider $reflection, array $entry): array
    {
        $none = LoadedFiles::none();
        try {
            return [match ($entry['kind']) {
                'const' => 'ok ' . PhpValues::canonical($evaluator->classConstant($entry['class'], $entry['member'], $none)),
                'from', 'fromStrict' => self::from($evaluator, $entry['class'], $entry['arg'] ?? 0, $entry['kind'] === 'fromStrict', $none),
                'value' => 'ok ' . PhpValues::canonical(self::value($evaluator, $entry['class'], $entry['member'], $none)),
                'new' => 'ok ' . PhpValues::canonical(self::instantiate($evaluator, $reflection, $entry['class'], $entry['props'] ?? [], $none)),
                'call' => self::call($evaluator, $reflection, $entry['class'], $entry['member'], $none),
                default => throw new RuntimeException('Unknown entry kind ' . $entry['kind']),
            }, null];
        } catch (ConstantRefusal $refusal) {
            return ['', $refusal];
        }
    }

    private static function from(ConstantEvaluator $evaluator, string $enum, int|string $value, bool $strict, LoadedFiles $loaded): string
    {
        $cases = $evaluator->enum($enum);
        $evaluator->enumUse($enum, $loaded);
        foreach ($cases as $case => $backing) {
            if ($backing === $value) {
                return 'ok ' . PhpValues::canonical(new EnumCaseValue($enum, (string) $case));
            }
        }

        return $strict ? 'throw ValueError' : 'ok n';
    }

    /**
     * `->value` of a case in a method body: the translator takes it from the enum's load, and refuses it
     * on a pure enum. A refusal of the whole load is an over-approximation here.
     */
    private static function value(ConstantEvaluator $evaluator, string $enum, string $case, LoadedFiles $loaded): int|string
    {
        try {
            $cases = $evaluator->enum($enum);
        } catch (ConstantRefusal $refusal) {
            throw $refusal->wrap('', false, true);
        }
        $evaluator->enumUse($enum, $loaded);
        $value = $cases[$case] ?? null;
        if ($value === null) {
            throw new ConstantRefusal(RefusalRule::PureEnumValue, sprintf('%s is not a backed enum.', $enum));
        }

        return $value;
    }

    /**
     * @param list<string> $properties
     * @return array<string, mixed>
     */
    private static function instantiate(ConstantEvaluator $evaluator, ReflectionProvider $reflection, string $class, array $properties, LoadedFiles $loaded): array
    {
        $evaluator->instantiation($class, $loaded);
        $values = [];
        foreach ($properties as $property) {
            // A default is memoized under the class whose declaration (or trait) holds it: the first class of
            // the chain with a value. A default that is null everywhere is null.
            $values[$property] = null;
            for ($current = $reflection->getClass($class); $current !== null && $values[$property] === null; $current = $current->getParentClass()) {
                $values[$property] = $evaluator->memoized($current->getName(), 'prop', $property);
            }
        }

        return $values;
    }

    /**
     * A call without the argument of the first parameter, which the oracle returns: the class load of an
     * inlined call, then the default evaluated in the method's class and fitted to the parameter's type,
     * as the translator coerces it.
     */
    private static function call(ConstantEvaluator $evaluator, ReflectionProvider $reflection, string $class, string $method, LoadedFiles $loaded): string
    {
        $evaluator->classLoad($class, $loaded);
        $owner = $reflection->getClass($class);
        [$classLike, $namespace] = $evaluator->declaration($owner->getName(), $owner->getFileName(), null);
        foreach ($classLike->stmts as $statement) {
            $parameter = $statement instanceof Stmt\ClassMethod && $statement->name->toString() === $method ? $statement->params[0] ?? null : null;
            if ($parameter === null || $parameter->default === null) {
                continue;
            }
            $parent = $owner->getParentClass()?->getName();
            $value = $evaluator->interpreter()->evaluate($parameter->default, new EvaluationScope($owner->getName(), $parent, $namespace), 'The default value of the parameter');
            if ($parameter->type !== null) {
                $literalNull = $parameter->default instanceof Expr\ConstFetch && $parameter->default->name->toLowerString() === 'null';
                $value = DeclaredType::fromNode($parameter->type, $owner->getName(), $parent)->fit($value, $evaluator->isA(...), $literalNull, 'The parameter', true);
            }

            return 'ok ' . PhpValues::canonical($value);
        }

        throw new RuntimeException(sprintf('Harness failure: %s::%s() has no parameter with a default.', $class, $method));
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
     * Each entry's outcome in each configuration. A shared file is first compiled alone: a diagnostic
     * there is charged to every entry of the file. Then the entries run in processes of their own
     * configuration, all configurations at once: shared classes in large shards; the programs with files
     * of their own in shards of 40, where no two entries of one program meet, since PHP evaluates a member
     * once per process and reports its diagnostic only to the first entry that reads it; the fixture
     * files, which can run code when they are included, one per process.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<string> $shared
     * @param array<string, string> $classmap
     * @param array<string, array{string, list<string>}> $configurations
     * @return array<string, array<int, string>> configuration => entry index => outcome
     */
    private function runPhp(string $directory, array $entries, array $shared, array $classmap, array $configurations): array
    {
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
        $tasks = [];
        foreach ($configurations as $name => $configuration) {
            $tasks = [...$tasks, ...self::tasks($name, $configuration, $compileEntries, 1)];
        }
        $compiled = $this->runTasks($directory, $tasks);

        $outcomes = [];
        $tasks = [];
        foreach ($configurations as $name => $configuration) {
            $broken = [];
            foreach ($compiled[$name] ?? [] as $index => $outcome) {
                if ($outcome !== 'ok i:0') {
                    $broken[$compileEntries[$index]['class']] = $outcome;
                }
            }
            $groups = [[], [], []];
            $layers = [];
            foreach ($entries as $index => $entry) {
                if (isset($broken[$entry['class']])) {
                    $outcomes[$name][$index] = 'compile ' . $broken[$entry['class']];
                } elseif (($entry['fixture'] ?? false) || ($entry['isolate'] ?? false)) {
                    $groups[2][$index] = $entry;
                } elseif (isset($sharedClasses[$entry['class']])) {
                    $groups[0][$index] = $entry;
                } else {
                    // The n-th entry of every program goes to layer n.
                    $program = (string) ($entry['program'] ?? $entry['id']);
                    $layers[$program] = ($layers[$program] ?? -1) + 1;
                    $groups[1][$layers[$program]][$index] = $entry;
                }
            }
            $tasks = [...$tasks, ...self::tasks($name, $configuration, $groups[0], self::SHARD)];
            foreach ($groups[1] as $layer) {
                $tasks = [...$tasks, ...self::tasks($name, $configuration, $layer, 40)];
            }
            $tasks = [...$tasks, ...self::tasks($name, $configuration, $groups[2], 1)];
        }
        foreach ($this->runTasks($directory, $tasks) as $name => $results) {
            foreach ($results as $index => $outcome) {
                $outcomes[$name][$index] = $outcome;
            }
        }

        return $outcomes;
    }

    /**
     * @param array{string, list<string>} $configuration
     * @param array<int, array<string, mixed>> $entries entry index => entry
     * @param positive-int $size
     * @return list<array{string, string, list<string>, array<int, array<string, mixed>>}>
     */
    private static function tasks(string $name, array $configuration, array $entries, int $size): array
    {
        $tasks = [];
        foreach (array_chunk($entries, $size, true) as $chunk) {
            $tasks[] = [$name, $configuration[0], $configuration[1], $chunk];
        }

        return $tasks;
    }

    /**
     * Runs each task (a configuration and some entries) in a process, as many at once as
     * {@see defaultJobs()} (or `CONTRACTS_CONSTANT_ORACLE_JOBS`). A fatal error or a crash ends a process: the task runs again in a
     * new one without the entries that already have an outcome. An entry with no line once its task is done is a
     * failure of the harness, not an outcome.
     *
     * @param list<array{string, string, list<string>, array<int, array<string, mixed>>}> $tasks
     * @return array<string, array<int, string>> configuration => entry index => outcome
     */
    private function runTasks(string $directory, array $tasks): array
    {
        $outcomes = [];
        $pending = [];
        foreach ($tasks as [$name, $mode, $flags, $chunk]) {
            $file = (string) tempnam(sys_get_temp_dir(), 'dc');
            file_put_contents($file, json_encode(array_values($chunk), JSON_THROW_ON_ERROR));
            $pending[] = [$file, $name, $mode, $flags, array_keys($chunk), []];
        }
        $running = [];
        $silentCrashes = [];
        $jobs = max(1, (int) (getenv('CONTRACTS_CONSTANT_ORACLE_JOBS') ?: self::defaultJobs()));
        while ($pending !== [] || $running !== []) {
            while (count($running) < $jobs && $pending !== []) {
                [$file, $name, $mode, $flags, $indexes, $done] = array_shift($pending);
                $process = new Process([PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'memory_limit=512M', ...$flags, __DIR__ . '/../Support/ConstantCorpus/oracle.php', $directory, $file, '0', $mode, implode(',', $done)]);
                $process->setTimeout(600);
                $process->start();
                $this->processes[0]++;
                $this->processes[1] += $done === [] ? 0 : 1;
                $running[] = [$process, $file, $name, $mode, $flags, $indexes];
            }
            foreach ($running as $key => [$process, $file, $name, $mode, $flags, $indexes]) {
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
                    if (preg_match('/^(\d+) (ok|diag|throw|fatal)(?: (.*))?$/', $line, $match) !== 1 || !isset($indexes[(int) $match[1]])) {
                        throw new RuntimeException(sprintf("Harness failure: unexpected oracle output %s\n%s", $line, $process->getErrorOutput()));
                    }
                    $lines[(int) $match[1]] = rtrim($match[2] . ' ' . ($match[3] ?? ''));
                    if ($match[2] === 'fatal') {
                        $fatal = (int) $match[1];
                    }
                }
                // A crash of PHP prints no fatal line. It is charged to the entry whose marker came last, as a fatal
                // error, since PHP does not run that code either: PHP 8.3 crashes on an enum that uses a trait with a
                // constant named like one of its cases, which PHP 8.4 rejects with a fatal error.
                if ($fatal === null && count($lines) < count($indexes) && self::crashed($process)) {
                    $crashed = self::lastMarker($process->getErrorOutput());
                    if ($crashed !== null && isset($indexes[$crashed]) && !isset($lines[$crashed])) {
                        $lines[$crashed] = 'fatal ' . base64_encode(sprintf('PHP crashed (exit code %s)', var_export($process->getExitCode(), true)));
                        $fatal = $crashed;
                    }
                }
                $printed = self::stderrByEntry($process->getErrorOutput());
                foreach ($lines as $position => $outcome) {
                    $stderr = ($printed[-1] ?? '') . ($printed[$position] ?? '');
                    if (str_starts_with($outcome, 'ok ') && $stderr !== '') {
                        $outcome = 'diag stderr ' . substr($stderr, 0, 100);
                    }
                    $outcomes[$name][$indexes[$position]] = $outcome;
                }
                $done = [];
                foreach ($indexes as $position => $index) {
                    if (isset($outcomes[$name][$index])) {
                        $done[] = $position;
                    }
                }
                if ($fatal !== null) {
                    $pending[] = [$file, $name, $mode, $flags, $indexes, $done];
                    continue;
                }
                if (count($done) !== count($indexes) && self::crashed($process) && ($silentCrashes[$file] = ($silentCrashes[$file] ?? 0) + 1) <= self::SILENT_CRASH_RETRIES) {
                    // PHP died with no marker to charge it to (CI, PHP 8.5.14 on Windows with OPcache: exit code
                    // -1073741819, no output at all, on runs of the same corpus that pass). The entries that
                    // already have an outcome are kept and the others run again; a crash that comes back every
                    // time is still reported below.
                    $pending[] = [$file, $name, $mode, $flags, $indexes, $done];
                    continue;
                }
                @unlink($file);
                if (count($done) !== count($indexes)) {
                    throw new RuntimeException(sprintf("Harness failure: the oracle printed no line for %d entries of a task of %s (exit code %s)\n%s\n%s", count($indexes) - count($done), $name, var_export($process->getExitCode(), true), substr($process->getOutput(), -500), substr($process->getErrorOutput(), -500)));
                }
            }
            usleep(5_000);
        }

        return $outcomes;
    }

    /**
     * One process per processor, at least 4 and at most {@see MAX_JOBS}.
     */
    private static function defaultJobs(): int
    {
        $processors = (int) getenv('NUMBER_OF_PROCESSORS');
        if ($processors === 0 && is_readable('/proc/cpuinfo')) {
            $processors = substr_count((string) file_get_contents('/proc/cpuinfo'), "\nprocessor");
        }
        if ($processors === 0 && PHP_OS_FAMILY === 'Darwin') {
            $processors = (int) shell_exec('sysctl -n hw.ncpu');
        }

        return min(self::MAX_JOBS, max(4, $processors));
    }

    /**
     * Whether PHP itself died: killed by a signal, a Windows exception code (negative), or a shell's 128 + signal.
     * PHP ends with 255 after a fatal error, which the shutdown function of the oracle reports.
     */
    private static function crashed(Process $process): bool
    {
        $code = $process->getExitCode();

        return $process->hasBeenSignaled() || $code === null || $code < 0 || ($code > 128 && $code !== 255);
    }

    /**
     * The entry position of the last marker the oracle's process wrote on stderr, if any.
     */
    private static function lastMarker(string $stderr): ?int
    {
        return preg_match_all('/\x1E[ce](\d+)\n/', $stderr, $matches) > 0 ? (int) end($matches[1]) : null;
    }

    /**
     * What the oracle's process printed on stderr, by entry position (-1 before the first marker).
     *
     * @return array<int, string>
     */
    private static function stderrByEntry(string $stderr): array
    {
        $printed = [];
        $current = -1;
        foreach (preg_split('/\x1E([ce])(\d+)\n/', $stderr, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $n => $part) {
            match ($n % 3) {
                0 => $part === '' ? null : $printed[$current] = ($printed[$current] ?? '') . $part,
                2 => $current = (int) $part,
                default => null,
            };
        }

        return $printed;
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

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
 * Runs PHPStan on a copy of tests/CacheProject twice (cold + warm), then edits files that
 * proofs read but PHPStan does not see the verified file depend on, and checks that the next
 * run re-analyses each affected file: its result cache must not keep a proof that the edit
 * broke.
 *
 * Each case lives in its own single-method class (`src/Case*.php`), so disjoint edits can be
 * verified in one PHPStan run without any unrelated method masking a missing dependency. Cases
 * that share a dependency file (`Rank`, `B`, or the global `typeAliases` parameter) run in
 * separate batches so every single dependency edge is proven independently.
 *
 * The project runs on two workers, one file per job, so the files are spread over both,
 * as in a parallel run of a real project.
 */
final class ResultCacheTest extends TestCase
{
    use RequiresZ3;

    private const REANALYSED = 'reanalysed';

    private string $project = '';

    protected function tearDown(): void
    {
        if ($this->project !== '' && is_dir($this->project)) {
            self::remove($this->project);
        }
    }

    /**
     * Each entry is:
     * `[batch, className, classBody, editedFile, search (null to create), replace, expected]`
     * where `expected` is `"identifier: message fragment"` or {@see self::REANALYSED}.
     *
     * Batches:
     * - `batch1`: 21 breaking edits with completely disjoint dependency files
     * - `batch2`: 2 breaking edits whose dependency class (`Rank`, `B`) was already touched in `batch1`
     * - `reanalysed`: 6 disjoint `lib/` PHPDoc edits whose constructs are dropped by translation
     * - `typeAliases`: 1 edit to a constant named in the global `typeAliases` parameter (affects every file)
     *
     * @return iterable<string, array{string, string, string, string, string|null, string, string}>
     */
    public static function cases(): iterable
    {
        yield '#[\Deprecated] on an enum case of another file' => [
            'batch1',
            'CaseOld',
            <<<'PHP'
            final class CaseOld
            {
                #[Ensures('$result === E::Old')]
                public static function check(): E
                {
                    return E::Old;
                }
            }
            PHP,
            'src/E.php',
            "    case Old;",
            "    #[\\Deprecated]\n    case Old;",
            'contracts.unsupported: Enum case CacheProject\E::Old is deprecated',
        ];
        yield 'a class constant named only in a contract string' => [
            'batch1',
            'CaseLimit',
            <<<'PHP'
            final class CaseLimit
            {
                #[Ensures('$result === Limits::MAX')]
                public static function check(): int
                {
                    return 10;
                }
            }
            PHP,
            'src/Limits.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            'contracts.ensuresViolated: #[Ensures(\'$result === Limits::MAX\')]',
        ];
        yield 'a short name in a contract string gains a namespaced twin' => [
            'batch1',
            'CaseBase',
            <<<'PHP'
            final class CaseBase
            {
                // `Rate` is not imported: it resolves to the namespace first, then to the global class.
                #[Ensures('$result === Rate::BASE')]
                public static function check(): int
                {
                    return 5;
                }
            }
            PHP,
            'src/Rate.php',
            null,
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace CacheProject;\n\nfinal class Rate\n{\n    public const BASE = 6;\n}\n",
            'contracts.ensuresViolated: #[Ensures(\'$result === Rate::BASE\')]',
        ];
        yield 'a class constant in the PHPDoc range of a parameter' => [
            'batch1',
            'CaseCapped',
            <<<'PHP'
            final class CaseCapped
            {
                /**
                 * @param int<0, Caps::MAX> $x
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $x): int
                {
                    return $x;
                }
            }
            PHP,
            'src/Caps.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            'contracts.ensuresViolated: #[Ensures(\'$result <= 10\')]',
        ];
        yield 'a class constant in the PHPDoc range of a data class property of a third file' => [
            'batch1',
            'CaseBoxed',
            <<<'PHP'
            final class CaseBoxed
            {
                // Box's PHPDoc bounds its amount by a constant of a third file.
                #[Ensures('$result->amount <= 10')]
                public static function check(Box $box): Box
                {
                    return $box;
                }
            }
            PHP,
            'src/Amounts.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            'contracts.ensuresViolated: #[Ensures(\'$result->amount <= 10\')]',
        ];
        yield 'value-of<> an enum of another file' => [
            'batch1',
            'CaseRank',
            <<<'PHP'
            final class CaseRank
            {
                /**
                 * @param value-of<Priority> $p
                 */
                #[Ensures('$result <= 3')]
                public static function check(int $p): int
                {
                    return $p;
                }
            }
            PHP,
            'src/Priority.php',
            'case Only = 3;',
            'case Only = 4;',
            'contracts.ensuresViolated: #[Ensures(\'$result <= 3\')]',
        ];
        yield 'key-of<> a class constant' => [
            'batch1',
            'CaseKeyed',
            <<<'PHP'
            final class CaseKeyed
            {
                /**
                 * @param key-of<Keys::MAP> $k
                 */
                #[Ensures('$result <= 3')]
                public static function check(int $k): int
                {
                    return $k;
                }
            }
            PHP,
            'src/Keys.php',
            '[3 =>',
            '[4 =>',
            'contracts.ensuresViolated: Counterexample: $k = 4',
        ];
        yield 'an alias of @phpstan-type imported with @phpstan-import-type' => [
            'batch1',
            'CaseShare',
            <<<'PHP'
            /**
             * @phpstan-import-type Share from Shares
             */
            final class CaseShare
            {
                /**
                 * @param Share $s
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $s): int
                {
                    return $s;
                }
            }
            PHP,
            'src/Shares.php',
            '@phpstan-type Share int<0, 10>',
            '@phpstan-type Share int<0, 11>',
            'contracts.ensuresViolated: Counterexample: $s = 11',
        ];
        yield 'a constant of the class a @template is bound to' => [
            'batch1',
            'CaseTier',
            <<<'PHP'
            final class CaseTier
            {
                /**
                 * @template T of Tiers
                 * @param class-string<T> $tier
                 * @param int<0, T::TOP> $tiered
                 */
                #[Ensures('$result <= 10')]
                public static function check(string $tier, int $tiered): int
                {
                    return $tiered;
                }
            }
            PHP,
            'src/Tiers.php',
            'public const TOP = 10;',
            'public const TOP = 11;',
            'contracts.ensuresViolated: $tiered = 11',
        ];
        yield 'a class constant declared by the parent' => [
            'batch1',
            'CaseParentConstant',
            <<<'PHP'
            final class CaseParentConstant
            {
                /**
                 * @param int<0, Rank::TOP> $inherited
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $inherited): int
                {
                    return $inherited;
                }
            }
            PHP,
            'src/RankBase.php',
            'public const TOP = 10;',
            'public const TOP = 11;',
            'contracts.ensuresViolated: Counterexample: $inherited = 11',
        ];
        yield 'a class constant whose initializer reads a constant of another file' => [
            'batch1',
            'CaseChained',
            <<<'PHP'
            final class CaseChained
            {
                /**
                 * @param int<0, Chain::MAX> $chained
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $chained): int
                {
                    return $chained;
                }
            }
            PHP,
            'src/ChainEnd.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            'contracts.ensuresViolated: Counterexample: $chained = 11',
        ];
        yield 'self:: constant whose initializer reads a constant of another file' => [
            'batch1',
            'CaseOwn',
            <<<'PHP'
            final class CaseOwn
            {
                public const OWN = OwnEnd::MAX;

                /**
                 * @param int<0, self::OWN> $own
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $own): int
                {
                    return $own;
                }
            }
            PHP,
            'src/OwnEnd.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            'contracts.ensuresViolated: Counterexample: $own = 11',
        ];
        yield 'value-of<> an enum whose case reads a constant of another file' => [
            'batch1',
            'CaseLevel',
            <<<'PHP'
            final class CaseLevel
            {
                /**
                 * @param value-of<Level> $level
                 */
                #[Ensures('$result <= 3')]
                public static function check(int $level): int
                {
                    return $level;
                }
            }
            PHP,
            'src/LevelEnd.php',
            'public const TOP = 3;',
            'public const TOP = 4;',
            'contracts.ensuresViolated: Counterexample: $level = 4',
        ];
        yield 'the body of a called method of another file' => [
            'batch1',
            'CaseBody',
            <<<'PHP'
            final class CaseBody
            {
                #[Ensures('$result === $bodied')]
                public static function check(int $bodied): int
                {
                    return B::same($bodied);
                }
            }
            PHP,
            'src/B.php',
            'return $value;',
            'return $value === 0 ? 1 : $value;',
            'contracts.ensuresViolated: Counterexample: $bodied = 0',
        ];
        yield 'the constructor of a class built with new gains a statement' => [
            'batch1',
            'CaseBuilt',
            <<<'PHP'
            final class CaseBuilt
            {
                #[Ensures('$result->amount === $built')]
                public static function check(int $built): R
                {
                    return new R($built);
                }
            }
            PHP,
            'src/R.php',
            "public int \$amount)\n    {\n    }",
            "public int \$amount)\n    {\n        assert(\$amount >= 0);\n    }",
            'contracts.unsupported: Cannot instantiate R: its constructor contains logic, which is not verified.',
        ];
        yield 'the parent of a class built with new, in a third file, gains a private destructor' => [
            'batch1',
            'CaseStamped',
            <<<'PHP'
            final class CaseStamped
            {
                #[Ensures('$result->stamp === $stamped')]
                public static function check(int $stamped): Stamp
                {
                    return new Stamp($stamped);
                }
            }
            PHP,
            'src/StampBase.php',
            'public const KIND = 1;',
            "public const KIND = 1;\n\n    private function __destruct()\n    {\n    }",
            'contracts.unsupported: Cannot instantiate Stamp: its destructor runs code that is not verified.',
        ];
        yield 'a trait used by a class built with new gains a destructor' => [
            'batch1',
            'CaseTagged',
            <<<'PHP'
            final class CaseTagged
            {
                #[Ensures('$result->tag === $tagged')]
                public static function check(int $tagged): Tagged
                {
                    return new Tagged($tagged);
                }
            }
            PHP,
            'src/Tags.php',
            'public const KIND = 1;',
            "public const KIND = 1;\n\n    public function __destruct()\n    {\n    }",
            'contracts.unsupported: Cannot instantiate Tagged: its destructor runs code that is not verified.',
        ];
        yield 'the body of a called method in a scanned directory, outside the analysed paths' => [
            'batch1',
            'CaseTaxed',
            <<<'PHP'
            final class CaseTaxed
            {
                #[Ensures('$result === $taxed')]
                public static function check(int $taxed): int
                {
                    return \Tax::rate($taxed);
                }
            }
            PHP,
            'lib/Tax.php',
            'return $value;',
            'return $value === 0 ? 1 : $value;',
            'contracts.ensuresViolated: Counterexample: $taxed = 0',
        ];
        yield 'an entry spread into a constant table from another file' => [
            'batch1',
            'CaseTable',
            <<<'PHP'
            final class CaseTable
            {
                #[Ensures('$result === 1000')]
                public static function check(): int
                {
                    return Units::FACTORS['kg'];
                }
            }
            PHP,
            'src/UnitBase.php',
            "['kg' => 1000]",
            "['kg' => 1001]",
            'contracts.ensuresViolated: #[Ensures(\'$result === 1000\')]',
        ];
        yield 'a member of a union checked with instanceof loses final in its own file' => [
            'batch1',
            'CaseWeighed',
            <<<'PHP'
            final class CaseWeighed
            {
                #[Ensures('$result === ($mass instanceof Gram)')]
                public static function check(Gram|Ounce $mass): bool
                {
                    return $mass instanceof Weight;
                }
            }
            PHP,
            'src/Ounce.php',
            'final readonly class Ounce',
            'readonly class Ounce',
            'contracts.unsupported: Ounce is not final, so a subclass of Ounce could also be an instance of Weight',
        ];
        yield 'a sibling case of a read enum case reads a constant of another file that becomes deprecated' => [
            'batch1',
            'CaseShade',
            <<<'PHP'
            final class CaseShade
            {
                #[Ensures('$result === "light"')]
                public static function check(): string
                {
                    return Shade::Light->value;
                }
            }
            PHP,
            'src/ShadeBase.php',
            "    public const DARK = 'dark';",
            "    #[\\Deprecated]\n    public const DARK = 'dark';",
            'contracts.unsupported: Enum CacheProject\Shade evaluates all its cases and constants when one is read, and its case Dark is refused: Constant CacheProject\ShadeBase::DARK is deprecated',
        ];
        yield 'a typed constant whose initializer reads a constant of another file' => [
            'batch1',
            'CaseTyped',
            <<<'PHP'
            final class CaseTyped
            {
                #[Ensures('$result === 10')]
                public static function check(): int
                {
                    return Typed::LIMIT;
                }
            }
            PHP,
            'src/TypedEnd.php',
            'public const LIMIT = 10;',
            "public const LIMIT = 'ten';",
            'contracts.unsupported: Constant CacheProject\Typed::LIMIT is declared int but its value is \'ten\'',
        ];

        // Second batch: edits whose dependency class (Rank, B) was already touched in batch1.
        yield 'a class constant declared by a trait' => [
            'batch2',
            'CaseTraitConstant',
            <<<'PHP'
            final class CaseTraitConstant
            {
                /**
                 * @param int<0, Rank::LOW> $used
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $used): int
                {
                    return $used;
                }
            }
            PHP,
            'src/RankTrait.php',
            'public const LOW = 10;',
            'public const LOW = 11;',
            'contracts.ensuresViolated: Counterexample: $used = 11',
        ];
        yield 'a private constant read by the body of a called method' => [
            'batch2',
            'CaseSecret',
            <<<'PHP'
            final class CaseSecret
            {
                #[Ensures('$result === 7')]
                public static function check(): int
                {
                    return B::step();
                }
            }
            PHP,
            'src/B.php',
            'private const STEP = 7;',
            'private const STEP = 8;',
            'contracts.ensuresViolated: #[Ensures(\'$result === 7\')]',
        ];

        // Third batch: disjoint lib/ PHPDoc edits whose constructs are dropped by translation.
        yield '@extends of a data class naming a constant (not read by the proof)' => [
            'reanalysed',
            'CaseHeld',
            <<<'PHP'
            final class CaseHeld
            {
                #[Ensures('$result === $held->value')]
                public static function check(\Held $held): int
                {
                    return $held->value;
                }
            }
            PHP,
            'lib/LibGrades.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            self::REANALYSED,
        ];
        yield 'a conditional return type naming a constant (not read by the proof)' => [
            'reanalysed',
            'CaseConditional',
            <<<'PHP'
            final class CaseConditional
            {
                /**
                 * @return ($x is positive-int ? int<1, \LibCap::MAX> : int<0, 0>)
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $x): int
                {
                    return $x > 0 ? 1 : 0;
                }
            }
            PHP,
            'lib/LibCap.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            self::REANALYSED,
        ];
        yield '@mixin (not read by the proof)' => [
            'reanalysed',
            'CaseMixin',
            <<<'PHP'
            /**
             * @mixin \LibExtra
             */
            final class CaseMixin
            {
                #[Ensures('$result === 1')]
                public static function check(): int
                {
                    return 1;
                }
            }
            PHP,
            'lib/LibExtra.php',
            'public const VERSION = 1;',
            'public const VERSION = 2;',
            self::REANALYSED,
        ];
        yield '@method (not read by the proof)' => [
            'reanalysed',
            'CaseMagic',
            <<<'PHP'
            /**
             * @method static int magic(\LibMagic $magic)
             */
            final class CaseMagic
            {
                #[Ensures('$result === 1')]
                public static function check(): int
                {
                    return 1;
                }
            }
            PHP,
            'lib/LibMagic.php',
            'public const VERSION = 1;',
            'public const VERSION = 2;',
            self::REANALYSED,
        ];
        yield 'class-string<> (not read by the proof)' => [
            'reanalysed',
            'CaseClassString',
            <<<'PHP'
            final class CaseClassString
            {
                /**
                 * @param class-string<\LibClass> $class
                 */
                #[Ensures('$result === 1')]
                public static function check(string $class): int
                {
                    return 1;
                }
            }
            PHP,
            'lib/LibClass.php',
            'public const VERSION = 1;',
            'public const VERSION = 2;',
            self::REANALYSED,
        ];
        yield 'an enum case as a PHPDoc type' => [
            'reanalysed',
            'CaseTint',
            <<<'PHP'
            final class CaseTint
            {
                /**
                 * @param \LibTint::Red $tint
                 */
                #[Ensures('$result === $tint')]
                public static function check(\LibTint $tint): \LibTint
                {
                    return $tint;
                }
            }
            PHP,
            'lib/LibTint.php',
            "    case Blue;\n",
            "    case Blue;\n    case Green;\n",
            self::REANALYSED,
        ];

        // Fourth batch: global typeAliases configuration (invalidates every verified file).
        yield 'an alias of the typeAliases parameter naming a class constant' => [
            'typeAliases',
            'CaseCeiled',
            <<<'PHP'
            final class CaseCeiled
            {
                /**
                 * @param Ceiled $ceiled
                 */
                #[Ensures('$result <= 10')]
                public static function check(int $ceiled): int
                {
                    return $ceiled;
                }
            }
            PHP,
            'src/Ceiling.php',
            'public const MAX = 10;',
            'public const MAX = 11;',
            'contracts.ensuresViolated: Counterexample: $ceiled = 11',
        ];
    }

    public function testEachEditReanalysesTheFilesWhoseProofsReadIt(): void
    {
        $z3 = $this->requireZ3();
        $allCases = iterator_to_array(self::cases());
        $this->project = $this->copyProject($z3, $allCases);

        self::assertSame([], $this->analyse(false)['errors'], 'cold run');
        $warm = $this->analyse(true);
        self::assertSame([], $warm['errors'], 'warm run');
        self::assertStringContainsString('Result cache restored', $warm['stderr'], 'the warm run uses the result cache');

        /** @var array<string, list<array{string, string, string, string|null, string, string}>> $byBatch */
        $byBatch = [];
        foreach ($allCases as $label => [$batch, $className, , $file, $search, $replace, $expected]) {
            $byBatch[$batch][] = [$label, $className, $file, $search, $replace, $expected];
        }

        $expectedErrorFiles = [];
        $failures = [];

        // `reanalysed` runs first: files that already report an error are reanalysed on the next
        // run on PHPStan 2.3.0, which would inflate its count.
        foreach (['reanalysed', 'batch1', 'batch2', 'typeAliases'] as $batch) {
            $entries = $byBatch[$batch] ?? [];
            foreach ($entries as [$label, , $file, $search, $replace]) {
                $this->applyEdit($label, $file, $search, $replace);
            }

            $run = $this->analyse(true);
            self::assertStringContainsString('Result cache restored', $run['stderr'], $batch . ': the run uses the result cache');

            if ($batch === 'reanalysed') {
                $expectedCount = count($entries);
                if (!str_contains($run['stderr'], sprintf('Result cache restored. %d files will be reanalysed.', $expectedCount))) {
                    $failures[] = sprintf('reanalysed batch: expected %d files reanalysed (%s)', $expectedCount, self::restored($run['stderr']));
                }
            } else {
                foreach ($entries as [$label, $className, , , , $expected]) {
                    $consumerFile = 'src/' . $className . '.php';
                    $expectedErrorFiles[] = $consumerFile;
                    [$identifier, $fragment] = explode(': ', $expected, 2);
                    $matching = array_filter(
                        $run['errors'][$consumerFile] ?? [],
                        static fn (array $error): bool => $error['identifier'] === $identifier && str_contains($error['message'], $fragment),
                    );
                    if ($matching === []) {
                        $failures[] = sprintf('%s: %s does not report %s (%s)', $label, $consumerFile, $expected, self::restored($run['stderr']));
                    }
                }
            }

            $outside = array_diff(array_keys($run['errors']), $expectedErrorFiles);
            self::assertSame([], $outside, $batch . ': unexpected files report errors: ' . json_encode($run['errors']));
        }

        self::assertSame([], $failures, 'stale proofs');
    }

    /**
     * The edges of the need graph of check 7 (the files that the declarations of a file need) are memoized
     * for the whole run. `First` and `Second` verify a read of `Holder1` and of `Holder2`: both holders have a
     * global constant that reads `Other`, and `Other` has one that reads `Deep`. First reads `Deep` when it
     * visits `Other`. Second does not visit `Other`, its parent, and takes the edges of `Other` from the
     * memo. `Deep` then needs `Holder2`: Second must be analysed again, and refused like First, although
     * only what the memoized edges read tells its cache that `Deep.php` matters. One worker, so that both
     * files share the memo as they do when a project runs on one process.
     */
    public function testAFileThatTakesTheEdgesFromTheMemoDependsOnTheFilesThatDecidedThem(): void
    {
        $z3 = $this->requireZ3();
        $this->project = $this->edgesProject($z3);

        self::assertSame([], $this->analyse(false)['errors'], 'cold run');
        $warm = $this->analyse(true);
        self::assertSame([], $warm['errors'], 'warm run');
        self::assertStringContainsString('Result cache restored. 0 files will be reanalysed.', $warm['stderr'], 'the warm run uses the result cache');

        file_put_contents($this->project . '/lib/Deep.php', self::edgesFile("class Deep extends Holder2\n{\n    public const X = 1;\n}"));
        $edited = $this->analyse(true);

        self::assertStringContainsString('Result cache restored', $edited['stderr']);
        foreach (['src/First.php', 'src/Second.php'] as $file) {
            $matching = array_filter(
                $edited['errors'][$file] ?? [],
                static fn (array $error): bool => $error['identifier'] === 'contracts.unsupported' && str_contains($error['message'], 'and loading that file needs this file again'),
            );
            self::assertNotSame([], $matching, sprintf('%s reports the declaration-order refusal (%s)', $file, self::restored($edited['stderr'])));
        }
    }

    /**
     * `append()` holds on Linux and macOS and fails on Windows, where PHP_EOL is two bytes. Turning Windows off
     * in the configuration removes the error, and the result cache follows the setting in both directions. A run
     * with no change then restores the result cache and re-analyses no file.
     *
     * The proof cache is keyed by the script, which holds the value of the system: Linux and macOS share one
     * entry, Windows has its own, and a change of the set of systems asks for no script it has not seen.
     */
    public function testChangingThePlatformsRemovesAnErrorThatOnlyOneSystemHad(): void
    {
        $z3 = $this->requireZ3();
        $this->project = $this->platformProject($z3, true);

        $cold = $this->analyse(false);
        $this->assertWindowsOnlyError($cold['errors'], 'cold run');
        $proofs = $this->proofEntries();
        self::assertCount(2, $proofs, 'One entry for the script of Linux and macOS, one for the script of Windows.');

        file_put_contents($this->project . '/phpstan.neon', $this->platformConfiguration($z3, false));
        $withoutWindows = $this->analyse(true);
        self::assertSame([], $withoutWindows['errors'], 'The error of the system that is turned off is gone.');
        self::assertSame($proofs, $this->proofEntries(), 'The script of Linux and macOS is the same, so its entry is found, and no other is asked.');

        $unchanged = $this->analyse(true);
        self::assertSame([], $unchanged['errors'], 'A rerun with no change reports nothing.');
        self::assertStringContainsString('Result cache restored. 0 files will be reanalysed.', $unchanged['stderr'], 'A rerun with no change restores the result cache.');

        file_put_contents($this->project . '/phpstan.neon', $this->platformConfiguration($z3, true));
        $withWindows = $this->analyse(true);
        $this->assertWindowsOnlyError($withWindows['errors'], 'Windows turned on again');
        self::assertSame($proofs, $this->proofEntries(), 'The entry of Windows was kept.');
    }

    /**
     * @param array<string, list<array{message: string, identifier: string}>> $errors
     */
    private function assertWindowsOnlyError(array $errors, string $run): void
    {
        self::assertSame(['src/WindowsOnly.php'], array_keys($errors), $run);
        self::assertCount(1, $errors['src/WindowsOnly.php'], $run);
        self::assertSame('contracts.ensuresViolated', $errors['src/WindowsOnly.php'][0]['identifier'], $run);
        self::assertStringContainsString('Counterexample on Windows: ', $errors['src/WindowsOnly.php'][0]['message'], $run);
        self::assertStringContainsString('It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false.', $errors['src/WindowsOnly.php'][0]['message'], $run);
    }

    /**
     * @return list<string> the names of the entries of the proof cache, sorted
     */
    private function proofEntries(): array
    {
        $names = array_map('basename', glob($this->project . '/proofs/*.json') ?: []);
        sort($names);

        return $names;
    }

    private function platformProject(string $z3, bool $windows): string
    {
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $project = $temp . DIRECTORY_SEPARATOR . 'phpstan-contracts-platforms-' . bin2hex(random_bytes(6));
        mkdir($project);
        mkdir($project . '/src');
        file_put_contents($project . '/src/WindowsOnly.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace CachePlatforms;\n\nuse PhpstanContracts\\Attribute\\Ensures;\n\nfinal class WindowsOnly\n{\n    #[Ensures('strlen(\$result) === strlen(\$line) + 1')]\n    public static function append(string \$line): string\n    {\n        return \$line . PHP_EOL;\n    }\n}\n");
        file_put_contents($project . '/phpstan.neon', $this->platformConfiguration($z3, $windows, $project));

        return $project;
    }

    private function platformConfiguration(string $z3, bool $windows, ?string $project = null): string
    {
        $root = dirname(__DIR__, 2);
        $quote = static fn (string $value): string => "'" . str_replace("'", "''", str_replace('\\', '/', $value)) . "'";

        return implode("\n", [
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
            "\t\tcacheDirectory: " . $quote(($project ?? $this->project) . '/proofs'),
            "\t\tplatforms:",
            "\t\t\twindows: " . ($windows ? 'true' : 'false'),
            '',
        ]);
    }

    private static function edgesFile(string $declarations, string $imports = ''): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace CacheEdges;\n\n" . $imports . $declarations . "\n";
    }

    private function edgesProject(string $z3): string
    {
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $project = $temp . DIRECTORY_SEPARATOR . 'phpstan-contracts-edges-' . bin2hex(random_bytes(6));
        mkdir($project);
        mkdir($project . '/src');
        mkdir($project . '/lib');

        $verified = static fn (string $class, string $extends, string $holder): string => self::edgesFile(
            sprintf("final class %s%s\n{\n    #[Ensures('\$result === %s::K')]\n    public static function check(): int\n    {\n        return 1;\n    }\n}", $class, $extends, $holder),
            "use PhpstanContracts\\Attribute\\Ensures;\n\n",
        );
        $holder = static fn (string $class): string => self::edgesFile(sprintf("const %s = Other::X;\n\nclass %s\n{\n    public const K = 1;\n}", strtoupper($class) . '_CONSTANT', $class));
        file_put_contents($project . '/src/First.php', $verified('First', '', 'Holder1'));
        file_put_contents($project . '/src/Second.php', $verified('Second', ' extends Other', 'Holder2'));
        file_put_contents($project . '/lib/Holder1.php', $holder('Holder1'));
        file_put_contents($project . '/lib/Holder2.php', $holder('Holder2'));
        file_put_contents($project . '/lib/Other.php', self::edgesFile("const OTHER_CONSTANT = Deep::X;\n\nclass Other\n{\n    public const X = 1;\n}"));
        file_put_contents($project . '/lib/Deep.php', self::edgesFile("class Deep\n{\n    public const X = 1;\n}"));

        $root = dirname(__DIR__, 2);
        $quote = static fn (string $value): string => "'" . str_replace("'", "''", str_replace('\\', '/', $value)) . "'";
        file_put_contents($project . '/phpstan.neon', implode("\n", [
            'includes:',
            "\t- " . $quote($root . '/extension.neon'),
            'parameters:',
            "\tlevel: 0",
            "\tpaths:",
            "\t\t- src",
            "\tscanDirectories:",
            "\t\t- lib",
            "\ttmpDir: tmp",
            "\tparallel:",
            "\t\tmaximumNumberOfProcesses: 1",
            "\tbootstrapFiles:",
            "\t\t- " . $quote($root . '/vendor/autoload.php'),
            "\tcontracts:",
            "\t\tz3Binary: " . $quote($z3),
            "\t\tcacheDirectory: null",
            '',
        ]));

        return $project;
    }

    private function applyEdit(string $label, string $file, ?string $search, string $replace): void
    {
        $path = $this->project . '/' . $file;
        if ($search === null) {
            file_put_contents($path, $replace);

            return;
        }

        // Checked out with the line endings of the platform: edit with \n, write back with the file's own.
        $original = (string) file_get_contents($path);
        $ending = str_contains($original, "\r\n") ? "\r\n" : "\n";
        $contents = str_replace("\r\n", "\n", $original);
        self::assertStringContainsString($search, $contents, $label);
        file_put_contents($path, str_replace("\n", $ending, str_replace($search, $replace, $contents)));
    }

    private static function restored(string $stderr): string
    {
        return preg_match('(Result cache restored\. [^\r\n]*)', $stderr, $match) === 1 ? $match[0] : 'no result cache line';
    }

    /**
     * @param array<string, array{string, string, string, string, string|null, string, string}> $cases
     */
    private function copyProject(string $z3, array $cases): string
    {
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $project = $temp . DIRECTORY_SEPARATOR . 'phpstan-contracts-cache-' . bin2hex(random_bytes(6));
        $source = dirname(__DIR__) . '/CacheProject';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        mkdir($project);
        foreach ($files as $item) {
            assert($item instanceof SplFileInfo);
            $target = $project . substr($item->getPathname(), strlen($source));
            $item->isDir() ? mkdir($target) : copy($item->getPathname(), $target);
        }

        foreach ($cases as [, $className, $classBody]) {
            $sourceFile = "<?php\n\ndeclare(strict_types=1);\n\nnamespace CacheProject;\n\nuse PhpstanContracts\\Attribute\\Ensures;\n\n" . $classBody . "\n";
            file_put_contents($project . '/src/' . $className . '.php', $sourceFile);
        }

        $root = dirname(__DIR__, 2);
        $quote = static fn (string $value): string => "'" . str_replace("'", "''", str_replace('\\', '/', $value)) . "'";
        file_put_contents($project . '/phpstan.neon', strtr((string) file_get_contents($project . '/phpstan.neon.template'), [
            '{extension}' => $quote($root . '/extension.neon'),
            '{autoload}' => $quote($root . '/vendor/autoload.php'),
            '{z3}' => $quote($z3),
        ]));

        return $project;
    }

    /**
     * @return array{errors: array<string, list<array{message: string, identifier: string}>>, stderr: string}
     */
    private function analyse(bool $verbose): array
    {
        $phpstan = dirname(__DIR__, 2) . '/vendor/phpstan/phpstan/phpstan.phar';
        if (!is_file($phpstan)) {
            $phpstan = dirname(__DIR__, 2) . '/vendor/bin/phpstan';
        }
        $command = [PHP_BINARY, $phpstan, 'analyse', '-c', 'phpstan.neon', '--error-format=json', '--no-progress'];
        if ($verbose) {
            $command[] = '-vv';
        }
        $process = new Process($command, $this->project, timeout: 600);
        $process->run();

        $report = json_decode($process->getOutput(), true);
        self::assertIsArray($report, sprintf("PHPStan did not print a report (exit %s):\n%s\n%s", $process->getExitCode(), $process->getOutput(), $process->getErrorOutput()));
        self::assertSame([], $report['errors'] ?? [], 'PHPStan reports no general error');

        $errors = [];
        foreach ($report['files'] ?? [] as $file => $details) {
            $relative = str_replace('\\', '/', substr((string) $file, strlen($this->project) + 1));
            foreach ($details['messages'] as $message) {
                $errors[$relative][] = ['message' => (string) $message['message'], 'identifier' => (string) ($message['identifier'] ?? '')];
            }
        }

        return ['errors' => $errors, 'stderr' => $process->getErrorOutput()];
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

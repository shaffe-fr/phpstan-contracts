<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Rule;

use Closure;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PhpstanContracts\Contract\ContractClause;
use PhpstanContracts\Exception\InvariantViolation;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Report\Finding;
use PhpstanContracts\Report\GroupOutcome;
use PhpstanContracts\Report\PlatformReport;
use PhpstanContracts\Rule\PlatformEncodings;
use PhpstanContracts\Rule\PlatformGroup;
use PhpstanContracts\Rule\PlatformProofs;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Solver\ProofCache;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\EnsuresCheck;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\MethodEncoder;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\Platforms;
use PHPStan\Testing\PHPStanTestCase;

/**
 * The loop of one proof per platform, driven by closures that stand for the encoder: whether a closure
 * reads a platform value decides the groups, so no constant has to be accepted by the translation.
 */
final class PlatformProofsTest extends PHPStanTestCase
{
    private const SHADOWING = 'PhpstanContracts\Tests\Fixtures\Shadowing';

    private Lookups $lookups;

    private ScriptRenderer $renderer;

    /** @var list<Platform> the platforms the closure was called for, in order */
    private array $calls = [];

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../../extension.neon'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new Lookups(self::createReflectionProvider());
        $this->renderer = new ScriptRenderer();
        $this->calls = [];
    }

    public function testAMethodThatReadsNoPlatformValueIsOneGroupEncodedOnce(): void
    {
        $encodings = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(static fn (): int => 1));

        self::assertFalse($encodings->platformDependent);
        self::assertSame([Platform::cases()], $this->platformsOf($encodings));
        self::assertSame([Platform::Linux], $this->calls, 'encoded once, for the first platform');
        self::assertNull($encodings->groups[0]->script, 'a single encoding is not rendered to compare platforms');
        self::assertNull($encodings->everyPlatformExcluded);
    }

    public function testEqualScriptsForLinuxAndMacOsGiveTwoGroups(): void
    {
        $encodings = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_EOL'))));

        self::assertTrue($encodings->platformDependent);
        self::assertSame([[Platform::Linux, Platform::MacOs], [Platform::Windows]], $this->platformsOf($encodings));
        self::assertSame(Platform::cases(), $this->calls);
        self::assertNotSame($encodings->groups[0]->script, $encodings->groups[1]->script);
    }

    public function testAValueThatDiffersOnEachPlatformGivesThreeGroups(): void
    {
        $encodings = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_OS_FAMILY'))));

        self::assertSame([[Platform::Linux], [Platform::MacOs], [Platform::Windows]], $this->platformsOf($encodings));
    }

    public function testGroupsAreInCanonicalOrderWhateverTheOrderOfTheTargets(): void
    {
        $encodings = $this->proofs()->groupEncodings(
            [Platform::Windows, Platform::MacOs, Platform::Linux],
            $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_EOL'))),
        );

        self::assertSame([Platform::Windows, Platform::MacOs, Platform::Linux], $this->calls, 'encoded in the order of the targets');
        self::assertSame([[Platform::Linux, Platform::MacOs], [Platform::Windows]], $this->platformsOf($encodings));
    }

    public function testOnlyTheTargetsAreEncoded(): void
    {
        $encodings = $this->proofs()->groupEncodings(
            [Platform::Linux, Platform::Windows],
            $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_OS_FAMILY'))),
        );

        self::assertSame([[Platform::Linux], [Platform::Windows]], $this->platformsOf($encodings));
    }

    public function testARefusalBeforeAnyPlatformReadIsOneGroup(): void
    {
        $encodings = $this->proofs()->groupEncodings(Platform::cases(), function (): Encoding {
            $this->calls[] = $this->lookups->platform();

            throw new VerificationRejected('Refused everywhere.', 7);
        });

        self::assertFalse($encodings->platformDependent);
        self::assertSame([Platform::cases()], $this->platformsOf($encodings));
        self::assertSame('Refused everywhere.', $encodings->groups[0]->rejection?->getMessage());
        self::assertSame([Platform::Linux], $this->calls);
    }

    public function testRefusalsAreGroupedByMessageAndSolvedGroupsByScript(): void
    {
        $encodings = $this->proofs()->groupEncodings(Platform::cases(), function (): Encoding {
            $this->calls[] = $this->lookups->platform();
            $separator = $this->lookups->platformConstant('DIRECTORY_SEPARATOR');
            if ($separator === '/') {
                throw new VerificationRejected(sprintf('Refused with %s.', $separator), 7);
            }

            return self::encoding(1);
        });

        self::assertTrue($encodings->platformDependent);
        self::assertSame([[Platform::Linux, Platform::MacOs], [Platform::Windows]], $this->platformsOf($encodings));
        self::assertSame('Refused with /.', $encodings->groups[0]->rejection?->getMessage());
        self::assertNull($encodings->groups[0]->encoding);
        self::assertNotNull($encodings->groups[1]->encoding);
    }

    public function testAFalsePlatformConditionExcludesThePlatform(): void
    {
        $encodings = $this->proofs()->groupEncodings(
            Platform::cases(),
            $this->encodes(static fn (): int => 1),
            [self::clause('PHP_OS_FAMILY !== "Darwin"'), self::clause('$x > 0')],
            'N',
        );

        self::assertTrue($encodings->platformDependent, 'an excluded platform makes the method platform-dependent');
        self::assertSame([Platform::MacOs], $encodings->excluded);
        self::assertSame([['PHP_OS_FAMILY !== "Darwin"', [Platform::MacOs]]], $encodings->exclusions);
        self::assertSame([Platform::Linux, Platform::Windows], $this->calls, 'macOS is not encoded');
        self::assertSame([[Platform::Linux, Platform::Windows]], $this->platformsOf($encodings), 'the same script on both');
    }

    public function testANamespaceThatDeclaresItsOwnInArrayExcludesNoPlatform(): void
    {
        $requires = [self::clause('in_array(PHP_OS_FAMILY, ["Linux"], true)')];

        $shadowed = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(static fn (): int => 1), $requires, self::SHADOWING);
        self::assertSame([], $shadowed->excluded);
        self::assertFalse($shadowed->platformDependent);

        $this->calls = [];
        $global = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(static fn (): int => 1), $requires, 'N');
        self::assertSame([Platform::MacOs, Platform::Windows], $global->excluded);
    }

    public function testNamesPhpReadsInTheNamespaceExcludeNoPlatform(): void
    {
        foreach (['\Nope\PHP_OS_FAMILY !== "Darwin"', 'namespace\PHP_OS_FAMILY !== "Darwin"', 'namespace\false || PHP_OS_FAMILY !== "Darwin"', '\Nope\in_array(PHP_OS_FAMILY, ["Linux"], true)'] as $source) {
            $encodings = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(static fn (): int => 1), [self::clause($source)], 'N');

            self::assertSame([], $encodings->excluded, $source);
        }
    }

    public function testEveryTargetExcludedWithATurnedOffPlatformThatSatisfiesTheCondition(): void
    {
        $encodings = $this->proofs(new Platforms(['windows' => false]))->groupEncodings(
            [Platform::Linux, Platform::MacOs],
            $this->encodes(static fn (): int => 1),
            [self::clause('PHP_OS_FAMILY === "Windows"')],
            'N',
        );

        self::assertSame([], $encodings->groups);
        self::assertSame([], $this->calls, 'nothing is encoded');
        self::assertSame(
            'The preconditions exclude every system the proofs cover: #[Requires(\'PHP_OS_FAMILY === "Windows"\')] is false on Linux and macOS, so no call can satisfy them. If the code runs on Windows, set contracts.platforms.windows to true. Otherwise remove the #[Requires] that excludes the system it runs on.',
            $encodings->everyPlatformExcluded,
        );
    }

    public function testEveryTargetExcludedByTwoClausesThatNoSystemSatisfiesTogether(): void
    {
        $encodings = $this->proofs(new Platforms(['windows' => false]))->groupEncodings(
            [Platform::Linux, Platform::MacOs],
            $this->encodes(static fn (): int => 1),
            [self::clause('PHP_OS_FAMILY === "Linux"'), self::clause('PHP_OS_FAMILY === "Darwin"')],
            'N',
        );

        self::assertSame(
            'The preconditions exclude every system the proofs cover: #[Requires(\'PHP_OS_FAMILY === "Linux"\')] is false on macOS; #[Requires(\'PHP_OS_FAMILY === "Darwin"\')] is false on Linux, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs.',
            $encodings->everyPlatformExcluded,
        );
    }

    public function testEveryTargetExcludedWithEverySystemOn(): void
    {
        $encodings = $this->proofs()->groupEncodings(
            Platform::cases(),
            $this->encodes(static fn (): int => 1),
            [self::clause('in_array(PHP_OS_FAMILY, ["BSD", "Solaris"], true)')],
            'N',
        );

        self::assertSame(
            'The preconditions exclude every system the proofs cover: #[Requires(\'in_array(PHP_OS_FAMILY, ["BSD", "Solaris"], true)\')] is false on Linux, macOS and Windows, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs.',
            $encodings->everyPlatformExcluded,
        );
    }

    public function testEveryTargetExcludedWithTwoTurnedOffPlatformsThatSatisfyTheCondition(): void
    {
        $encodings = $this->proofs(new Platforms(['macos' => false, 'windows' => false]))->groupEncodings(
            [Platform::Linux],
            $this->encodes(static fn (): int => 1),
            [self::clause('PHP_OS_FAMILY !== "Linux"')],
            'N',
        );

        self::assertSame(
            'The preconditions exclude every system the proofs cover: #[Requires(\'PHP_OS_FAMILY !== "Linux"\')] is false on Linux, so no call can satisfy them. If the code runs on macOS and Windows, set contracts.platforms.macos and contracts.platforms.windows to true. Otherwise remove the #[Requires] that excludes the system it runs on.',
            $encodings->everyPlatformExcluded,
        );
    }

    public function testAGroupWithContradictoryAssumptionsGivesM6(): void
    {
        $encodings = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_EOL'))));
        $outcomes = array_map(
            static fn (PlatformGroup $group): GroupOutcome => GroupOutcome::checked(
                $group->platforms,
                $group->platforms === [Platform::Windows] ? [Finding::contradictory(3)] : [Finding::proven('contracts.ensuresViolated', 5, 'Postcondition.')],
            ),
            $encodings->groups,
        );

        $errors = (new PlatformReport(new Platforms()))->errors($outcomes);

        self::assertCount(1, $errors);
        self::assertSame('contracts.contradictoryRequires', $errors[0]->getIdentifier());
        self::assertSame(
            'The preconditions are contradictory on Windows: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on Windows. If the method must not be called on Windows, state it with #[Requires(\'PHP_OS_FAMILY !== "Windows"\')]. If the code never runs on Windows, set contracts.platforms.windows to false.',
            $errors[0]->getMessage(),
        );
    }

    public function testProofCacheKeysFollowTheScriptOfEachPlatform(): void
    {
        $cache = new ProofCache(null);
        $binary = (string) PHP_BINARY;

        $byFamily = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_OS_FAMILY'))));
        $keys = array_map(fn (PlatformGroup $group): string => $cache->key($binary, $this->scriptOf($group)), $byFamily->groups);
        self::assertCount(3, array_unique($keys), 'different scripts, different keys');

        $byLine = $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_EOL'))));
        self::assertSame([Platform::Linux, Platform::MacOs], $byLine->groups[0]->platforms, 'Linux and macOS have one script, so one key');
        self::assertSame(
            $cache->key($binary, $this->renderer->render(self::encoding(1))),
            $cache->key($binary, $this->scriptOf($byLine->groups[0])),
            'the key is the one of the script, whatever platform it is for',
        );
        self::assertNotSame($cache->key($binary, $this->scriptOf($byLine->groups[0])), $cache->key($binary, $this->scriptOf($byLine->groups[1])));
    }

    public function testTheIndependenceCheckAcceptsADeterministicEncoding(): void
    {
        foreach (['PHP_EOL', 'PHP_OS_FAMILY', null] as $constant) {
            $encodings = $this->proofs(check: true)->groupEncodings(
                Platform::cases(),
                $this->encodes(fn (): int => $constant === null ? 1 : strlen($this->lookups->platformConstant($constant))),
            );

            self::assertNotSame([], $encodings->groups);
        }
        self::assertCount(1 + 2 + 3 + 3 + 3 + 3, $this->calls, 'two more encodings with no platform value, three with one');
    }

    public function testTheIndependenceCheckEncodesThePlatformsInAnotherOrder(): void
    {
        $this->proofs(check: true)->groupEncodings(Platform::cases(), $this->encodes(fn (): int => strlen($this->lookups->platformConstant('PHP_EOL'))));

        self::assertSame([Platform::Linux, Platform::MacOs, Platform::Windows, Platform::Windows, Platform::Linux, Platform::MacOs], $this->calls);
    }

    public function testTheIndependenceCheckFailsOnAnEncodingThatIsNotDeterministic(): void
    {
        $count = 0;
        $proofs = $this->proofs(check: true);

        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessageMatches('/^Platform independence check: App\\\\Foo::bar, encoded again for macOS with fresh memos, where the analysis encoded it once, for Linux, and read no platform value, differs from the analysis: the scripts differ first at line \d+: /');
        $proofs->groupEncodings(Platform::cases(), $this->encodes(static function () use (&$count): int {
            return ++$count;
        }), [], null, 'App\Foo::bar');
    }

    public function testTheIndependenceCheckFailsOnAValueThatIsReadOnOnePlatformOnly(): void
    {
        $proofs = $this->proofs(check: true);

        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessage('Platform independence check: App\Foo::bar, encoded again for Windows with fresh memos, where the analysis encoded it once, for Linux, and read no platform value, reads a platform value, while the analysis read none.');
        $proofs->groupEncodings(Platform::cases(), $this->encodes(fn (): int => $this->lookups->platform() === Platform::Windows ? strlen($this->lookups->platformConstant('PHP_EOL')) : 1), [], null, 'App\Foo::bar');
    }

    public function testTheIndependenceCheckFailsOnAMemoThatIsNotKeyedByPlatform(): void
    {
        // The value is read outside the computation of the memo, so the entry is not keyed by platform: the
        // first platform encoded fills it for the others.
        $proofs = $this->proofs(check: true);

        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessageMatches('/encoded again for Windows with fresh memos and the platforms in the order Windows, Linux, macOS, differs from the analysis/');
        $proofs->groupEncodings(Platform::cases(), $this->encodes(function (): int {
            $value = strlen($this->lookups->platformConstant('PHP_EOL'));

            return $this->lookups->remember('PlatformProofsTest::unkeyed', 'k', static fn (): int => $value);
        }));
    }

    public function testTheIndependenceCheckComparesRefusals(): void
    {
        $count = 0;
        $proofs = $this->proofs(check: true);

        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessage('differs from the analysis: the analysis gave the refusal "Refused 1." (contracts.unsupported, line 7), the check gave the refusal "Refused 2." (contracts.unsupported, line 7).');
        $proofs->groupEncodings(Platform::cases(), static function () use (&$count): Encoding {
            throw new VerificationRejected(sprintf('Refused %d.', ++$count), 7);
        });
    }

    public function testWithoutTheCheckNothingIsEncodedAgain(): void
    {
        $count = 0;
        $this->proofs()->groupEncodings(Platform::cases(), $this->encodes(static function () use (&$count): int {
            return ++$count;
        }));

        self::assertSame([Platform::Linux], $this->calls);
    }

    private function proofs(?Platforms $platforms = null, bool $check = false): PlatformProofs
    {
        return new PlatformProofs(
            self::getContainer()->getByType(MethodEncoder::class),
            $this->renderer,
            $this->lookups,
            $platforms ?? new Platforms(),
            $check,
        );
    }

    /**
     * A stand-in for the encoder: an encoding whose script holds the number the closure gives.
     *
     * @param Closure(): int $value
     * @return Closure(): Encoding
     */
    private function encodes(Closure $value): Closure
    {
        return function () use ($value): Encoding {
            $this->calls[] = $this->lookups->platform();

            return self::encoding($value());
        };
    }

    private static function encoding(int $bound): Encoding
    {
        $encoding = new Encoding();
        $x = $encoding->declareInput('x', Sort::int());
        $encoding->assert(Smt::compare('>', $x, Smt::int(0)));
        $encoding->declareResult(Sort::int());
        $encoding->ensures[] = new EnsuresCheck('$result > 0', 5, Smt::compare('>', $x, Smt::int($bound)));

        return $encoding;
    }

    private function scriptOf(PlatformGroup $group): string
    {
        $encoding = $group->encoding;
        self::assertNotNull($encoding);

        return $group->script ?? $this->renderer->render($encoding);
    }

    /**
     * @return list<list<Platform>>
     */
    private function platformsOf(PlatformEncodings $encodings): array
    {
        return array_map(static fn (PlatformGroup $group): array => $group->platforms, $encodings->groups);
    }

    private static function clause(string $source): ContractClause
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source . ';');
        $statement = $statements[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        return new ContractClause($source, $statement->expr, 3);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\PlatformConstants;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\LineBreaks;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\PhpDocTypes;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Systems;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\WithoutWindows;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * The fixtures of PlatformRuleTest with contracts.platforms.macos and contracts.platforms.windows set to false:
 * the methods are proven for Linux alone. There is one proof for every method, so a message is today's text
 * and names no system, and there is no system to turn off, so no message carries a hint. Only the messages of
 * preconditions that no system satisfies name the systems.
 */
final class PlatformLinuxOnlyRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'platforms-linux-only.neon';
    }

    public function testInitializers(): void
    {
        $this->assertOutcomes([
            PlatformConstants::class => [
                'separator' => [],
                'root' => [],
                'rootOfAUnixSystem' => [],
                'listSeparator' => [],
                'extension' => [],
                'labelOfLinux' => [],
                'entriesOfTheTable' => ["contracts.ensuresViolated: Postcondition #[Ensures('\$result === 2')] can be violated. Counterexample: no parameters => \$result = 1 (return at line 60)."],
                'caseOfTheSeparator' => [],
                'valueOfACase' => [],
                'lineFeed' => ['contracts.unsupported: Newline::tryFrom() is not supported: Enum PhpstanContracts\Tests\Fixtures\PlatformConstants\Newline evaluates all its cases and constants when one is read, and its case Lf is refused: it has the same value as case Eol, so PHP throws an Error when it evaluates the enum. Give each case its own value.'],
                'constantNextToAMisfitOnWindows' => [],
            ],
        ]);
    }

    public function testBodiesAndContracts(): void
    {
        $this->assertOutcomes([
            LineBreaks::class => [
                'appendsALineBreak' => [],
                'appendsOneByte' => [],
                'endsAWord' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === 1')] can be violated. Counterexample: no parameters => \$result = \"ab\\x0A\" (return at line 27)."],
                'fullyQualified' => [],
            ],
            Systems::class => [
                'isNotMacos' => [],
                'isAKnownSystem' => [],
                'neverCalledOnMacos' => [],
                'callsTheMethodThatMacosExcludes' => [],
                'takesAOneByteLineBreak' => [],
                'onTwoSystemsAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Windows\"')] is false on Linux, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
            ],
            WithoutWindows::class => [
                'appendsTwoBytes' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 2')] can be violated. Counterexample: \$line = '' => \$result = \"\\x0A\" (return at line 16)."],
                // The one system the precondition allows is turned off: the advice is to turn it on.
                'runsOnWindowsOnly' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Windows\"')] is false on Linux, so no call can satisfy them. If the code runs on Windows, set contracts.platforms.windows to true. Otherwise remove the #[Requires] that excludes the system it runs on."],
                'runsOnLinuxAndOnMacosAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Darwin\"')] is false on Linux, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
            ],
        ]);
    }

    public function testPhpDocTypes(): void
    {
        $this->assertOutcomes([
            PhpDocTypes::class => [
                'takesTheSeparator' => [],
                'returnsTheSeparator' => [],
                'returnsASlashOrAnotherString' => ["contracts.returnType: The returned value can violate the declared return type `'/'|'\\\\'`. Counterexample: \$b = false => \$result = 'x' (return at line 38)."],
                'returnsTheSeparatorOrAnotherString' => ["contracts.returnType: The returned value can violate the declared return type `'/'|'\\\\'`. Counterexample: \$b = false => \$result = 'x' (return at line 45)."],
                'returnsABackslash' => [],
                'takesAValueOfTheEnum' => [],
                'takesAKeyOfTheTable' => [],
                'takesALineBreak' => [],
                'takesASeparatorThatDependsOnTheSystem' => [],
                'takesTheTable' => ['contracts.unsupported: Type array{Windows?: 1, BSD?: 1, Darwin?: 1, Solaris?: 1, Linux?: 1, Unknown?: 1, x: 2} is not supported: the optional key Windows may be missing, which is not modelled.'],
                // PHPStan reads this type otherwise than PHP only on Windows, which is turned off.
                'takesAKeyThatPhpstanOrdersOtherwise' => [],
                'takesAKeyWrittenWithLiterals' => [],
            ],
        ]);
    }

    /**
     * With one system there is nothing to tell apart: no message names a system or points to a setting,
     * unless it is about the preconditions that exclude systems.
     */
    public function testOnlyThePreconditionsThatNoSystemSatisfiesNameASystem(): void
    {
        $diagnostics = $this->diagnose([PlatformConstants::class, LineBreaks::class, Systems::class, WithoutWindows::class, PhpDocTypes::class]);

        $seen = 0;
        foreach ($diagnostics as $class => $methods) {
            foreach ($methods as $method => $list) {
                foreach ($list as $diagnostic) {
                    ++$seen;
                    if ($diagnostic->identifier === 'contracts.contradictoryRequires') {
                        continue;
                    }
                    self::assertDoesNotMatchRegularExpression('/Not verified on|Counterexample on|It is proven on|contracts\.platforms/', $diagnostic->message, $class . '::' . $method);
                }
            }
        }
        self::assertGreaterThan(5, $seen);
    }
}

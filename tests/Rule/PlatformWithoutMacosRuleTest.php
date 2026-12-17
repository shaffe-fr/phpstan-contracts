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
 * The fixtures of PlatformRuleTest with contracts.platforms.macos set to false: the methods are proven for
 * Linux and Windows. A message names those two systems only, and a hint names only the settings that are
 * still on.
 */
final class PlatformWithoutMacosRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'platforms-no-macos.neon';
    }

    public function testInitializers(): void
    {
        $this->assertOutcomes([
            PlatformConstants::class => [
                'separator' => [],
                'root' => [],
                'rootOfAUnixSystem' => ["contracts.ensuresViolated: Postcondition #[Ensures('\$result === \"/tmp\"')] can be violated. Counterexample on Windows: no parameters => \$result = '\\\\tmp' (return at line 36). It is proven on Linux. If the code never runs on Windows, set contracts.platforms.windows to false."],
                'listSeparator' => [],
                'extension' => [],
                'labelOfLinux' => [],
                'entriesOfTheTable' => ["contracts.ensuresViolated: Postcondition #[Ensures('\$result === 2')] can be violated. Counterexample on Linux: no parameters => \$result = 1 (return at line 60). It is proven on Windows. If the code never runs on Linux, set contracts.platforms.linux to false."],
                'caseOfTheSeparator' => [],
                'valueOfACase' => [],
                'lineFeed' => ['contracts.unsupported: Not verified on Linux: Newline::tryFrom() is not supported: Enum PhpstanContracts\Tests\Fixtures\PlatformConstants\Newline evaluates all its cases and constants when one is read, and its case Lf is refused: it has the same value as case Eol, so PHP throws an Error when it evaluates the enum. Give each case its own value. If the code never runs on Linux, set contracts.platforms.linux to false.'],
                'constantNextToAMisfitOnWindows' => ['contracts.unsupported: Not verified on Windows: PHP compiles the whole file that declares PhpstanContracts\Tests\Fixtures\PlatformConstants\WindowsOnlyType when it loads that class, and part of that file is refused: Constant PhpstanContracts\Tests\Fixtures\PlatformConstants\WindowsOnlyType::W is declared int but its value is \'a\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling. Fix the declared type or the value. If the code never runs on Windows, set contracts.platforms.windows to false.'],
            ],
        ]);
    }

    public function testBodiesAndContracts(): void
    {
        $this->assertOutcomes([
            LineBreaks::class => [
                'appendsALineBreak' => [],
                'appendsOneByte' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 1')] can be violated. Counterexample on Windows: \$line = '' => \$result = \"\\x0D\\x0A\" (return at line 21). It is proven on Linux. If the code never runs on Windows, set contracts.platforms.windows to false."],
                // It fails on both systems that are left: there is no system to turn off and no hint.
                'endsAWord' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === 1')] can be violated. Counterexample on Linux: no parameters => \$result = \"ab\\x0A\" (return at line 27). Counterexample on Windows: no parameters => \$result = \"ab\\x0D\\x0A\" (return at line 27)."],
                'fullyQualified' => [],
            ],
            Systems::class => [
                // macOS is not covered: the one system where these conditions fail is not asked.
                'isNotMacos' => [],
                'isAKnownSystem' => [],
                'neverCalledOnMacos' => [],
                'callsTheMethodThatMacosExcludes' => [],
                'takesAOneByteLineBreak' => ["contracts.contradictoryRequires: The preconditions are contradictory on Windows: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on Windows. If the method must not be called on Windows, state it with #[Requires('PHP_OS_FAMILY !== \"Windows\"')]. If the code never runs on Windows, set contracts.platforms.windows to false."],
                'onTwoSystemsAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Linux\"')] is false on Windows; #[Requires('PHP_OS_FAMILY === \"Windows\"')] is false on Linux, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
            ],
            WithoutWindows::class => [
                'appendsTwoBytes' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 2')] can be violated. Counterexample on Linux: \$line = '' => \$result = \"\\x0A\" (return at line 16). It is proven on Windows. If the code never runs on Linux, set contracts.platforms.linux to false."],
                'runsOnWindowsOnly' => [],
                'runsOnLinuxAndOnMacosAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Linux\"')] is false on Windows; #[Requires('PHP_OS_FAMILY === \"Darwin\"')] is false on Linux and Windows, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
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
                'returnsTheSeparatorOrAnotherString' => ["contracts.returnType: The returned value can violate the declared return type `'/'|'\\\\'`. Counterexample on Linux: \$b = false => \$result = 'x' (return at line 45). Counterexample on Windows: \$b = false => \$result = 'x' (return at line 45)."],
                'returnsABackslash' => [],
                'takesAValueOfTheEnum' => [],
                'takesAKeyOfTheTable' => [],
                'takesALineBreak' => [],
                'takesASeparatorThatDependsOnTheSystem' => [],
                'takesTheTable' => ['contracts.unsupported: Type array{Windows?: 1, BSD?: 1, Darwin?: 1, Solaris?: 1, Linux?: 1, Unknown?: 1, x: 2} is not supported: the optional key Windows may be missing, which is not modelled.'],
                // Refused where PHPStan reads the type otherwise than PHP does, which is Windows, and with no hint.
                'takesAKeyThatPhpstanOrdersOtherwise' => ['contracts.unsupported: Not verified on Windows: The PHPDoc type in '],
                'takesAKeyWrittenWithLiterals' => [],
            ],
        ]);
    }

    /**
     * Nothing in a message may name the system that is turned off.
     */
    public function testNoMessageNamesMacos(): void
    {
        $diagnostics = $this->diagnose([PlatformConstants::class, LineBreaks::class, Systems::class, WithoutWindows::class, PhpDocTypes::class]);

        $seen = 0;
        foreach ($diagnostics as $class => $methods) {
            foreach ($methods as $method => $list) {
                foreach ($list as $diagnostic) {
                    self::assertStringNotContainsString('macOS', $diagnostic->message, $class . '::' . $method);
                    self::assertStringNotContainsString('platforms.macos', $diagnostic->message, $class . '::' . $method);
                    ++$seen;
                }
            }
        }
        self::assertGreaterThan(10, $seen);
    }
}

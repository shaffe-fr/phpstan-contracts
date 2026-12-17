<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\PlatformConstants\LineBreaks;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\WithoutWindows;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * With contracts.platforms.windows set to false, the methods are proven for Linux and macOS only. Where the
 * two give the same script, a method is proven once and reported as any method is, naming no system.
 */
final class PlatformWithoutWindowsRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'platforms-no-windows.neon';
    }

    public function testLinuxAndMacosShareOneProof(): void
    {
        $this->assertOutcomes([
            WithoutWindows::class => [
                'appendsTwoBytes' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 2')] can be violated. Counterexample: \$line = '' => \$result = \"\\x0A\" (return at line 16)."],
                // The one system the precondition allows is turned off: the advice is to turn it on.
                'runsOnWindowsOnly' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Windows\"')] is false on Linux and macOS, so no call can satisfy them. If the code runs on Windows, set contracts.platforms.windows to true. Otherwise remove the #[Requires] that excludes the system it runs on."],
                'runsOnLinuxAndOnMacosAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Linux\"')] is false on macOS; #[Requires('PHP_OS_FAMILY === \"Darwin\"')] is false on Linux, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
            ],
            LineBreaks::class => [
                'appendsALineBreak' => [],
                // Refuted on Windows only, which is turned off.
                'appendsOneByte' => [],
                'endsAWord' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === 1')] can be violated. Counterexample: no parameters => \$result = \"ab\\x0A\" (return at line 27)."],
                'fullyQualified' => [],
            ],
        ]);
    }
}

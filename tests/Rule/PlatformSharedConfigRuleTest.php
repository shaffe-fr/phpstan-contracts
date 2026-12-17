<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\PlatformConstants\LineBreaks;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\WithoutWindows;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * The file that several projects share, with windows set to false, used alone: the setting applies, Windows is
 * not covered, and the Windows-only failure that PlatformInheritedConfigRuleTest reports is gone.
 */
final class PlatformSharedConfigRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'platforms-shared.neon';
    }

    public function testTheSharedFileTurnsWindowsOff(): void
    {
        $this->assertOutcomes([
            LineBreaks::class => [
                'appendsALineBreak' => [],
                // Refuted on Windows only, which the shared file turns off.
                'appendsOneByte' => [],
                'endsAWord' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === 1')] can be violated. Counterexample: no parameters => \$result = \"ab\\x0A\" (return at line 27)."],
                'fullyQualified' => [],
            ],
            WithoutWindows::class => [
                'appendsTwoBytes' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 2')] can be violated. Counterexample: \$line = '' => \$result = \"\\x0A\" (return at line 16)."],
                'runsOnWindowsOnly' => ['contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires(\'PHP_OS_FAMILY === "Windows"\')] is false on Linux and macOS, so no call can satisfy them. If the code runs on Windows, set contracts.platforms.windows to true.'],
                'runsOnLinuxAndOnMacosAtOnce' => ['contracts.contradictoryRequires: The preconditions exclude every system the proofs cover'],
            ],
        ]);
    }
}

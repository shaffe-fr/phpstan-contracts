<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\PlatformConstants\LineBreaks;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\WithoutWindows;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A project file that includes a file shared by several projects. The shared file sets windows to false and the
 * project file sets it to true: what the project file sets wins, so Windows is covered and a Windows-only
 * failure is reported. PhpstanContracts\Tests\Rule\PlatformSharedConfigRuleTest runs the shared file alone.
 *
 * The extension's own configuration is read first, as the extension installer arranges, so it never undoes a
 * setting of the project.
 */
final class PlatformInheritedConfigRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'platforms-inherited.neon';
    }

    public function testTheProjectFileWinsOverTheSharedFile(): void
    {
        $this->assertOutcomes([
            LineBreaks::class => [
                'appendsALineBreak' => [],
                'appendsOneByte' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 1')] can be violated. Counterexample on Windows: \$line = '' => \$result = \"\\x0D\\x0A\" (return at line 21). It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false."],
                'endsAWord' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === 1')] can be violated. Counterexample on Linux and macOS: no parameters => \$result = \"ab\\x0A\" (return at line 27). Counterexample on Windows: no parameters => \$result = \"ab\\x0D\\x0A\" (return at line 27)."],
                'fullyQualified' => [],
            ],
            WithoutWindows::class => [
                'appendsTwoBytes' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 2')] can be violated. Counterexample on Linux and macOS: \$line = '' => \$result = \"\\x0A\" (return at line 16). It is proven on Windows. If the code never runs on Linux and macOS, set contracts.platforms.linux and contracts.platforms.macos to false."],
                // Windows is covered, so the one system this precondition allows is proven.
                'runsOnWindowsOnly' => [],
                'runsOnLinuxAndOnMacosAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Linux\"')] is false on macOS and Windows; #[Requires('PHP_OS_FAMILY === \"Darwin\"')] is false on Linux and Windows, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
            ],
        ]);
    }
}

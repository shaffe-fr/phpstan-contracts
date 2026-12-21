<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RoundUnknownVersion;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * PHP versions that include 8.3, whose round() is not the one of 8.4, as PHPStan reads them from phpVersion or composer.json.
 */
final class RoundVersionRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'php83-to-85.neon';
    }

    public function testRoundNeedsKnownPhpVersions(): void
    {
        $this->assertOutcomes([
            RoundUnknownVersion::class => [
                'halfAwayFromZero' => ['contracts.unsupported: round() is only supported when the code runs on PHP 8.4 or 8.5, whose round() the extension reproduces: its result changed in PHP 8.4, and an unknown later version can change it again. The code here can run on PHP 8.3.0 to 8.5.99. Require "php": "8.4.*" (or "~8.4.0 || ~8.5.0") in composer.json, or set phpVersion in the PHPStan configuration.'],
            ],
        ]);
    }
}
<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RoundUnknownVersion;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A range of PHP versions that includes one that is not released, such as the ^8.3 of a composer.json.
 */
final class RoundUnknownVersionRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'php83-to-86.neon';
    }

    public function testRoundNeedsKnownPhpVersions(): void
    {
        $this->assertOutcomes([
            RoundUnknownVersion::class => [
                'halfAwayFromZero' => ['contracts.unsupported: round() is only supported when the code runs on PHP 8.3, 8.4 or 8.5, whose round() the extension reproduces release by release: its result changed in PHP 8.4 and again in PHP 8.4.26 and 8.5.11, and a version that is not released yet can change it again. The code here can run on PHP 8.3.0 to 8.6.99. Give the PHP versions an upper bound in composer.json, such as "php": "~8.3.0 || ~8.4.0 || ~8.5.0" or "8.4.*", or set phpVersion in the PHPStan configuration.'],
            ],
        ]);
    }
}
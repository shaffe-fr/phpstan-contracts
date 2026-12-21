<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RoundAcrossVersions;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * PHP 8.3 to 8.5, as PHPStan reads them from phpVersion or composer.json: round() is proven for each algorithm.
 */
final class RoundVersionRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'php83-to-85.neon';
    }

    public function testRoundOfPhp83To85(): void
    {
        $this->assertOutcomes([
            RoundAcrossVersions::class => [
                'halfAwayFromZero' => [],
                'belowAHalfOnPhp84Only' => ['contracts.ensuresViolated: Counterexample: no parameters, on PHP 8.3 => $result = 1.0'],
                'eightPlacesOnPhp83' => ['contracts.unsupported: The precision of round() must be an integer literal from 0 to 7 when the code can run on PHP 8.3, which computes log10() and pow() of the C library for a value below 1e-8 and a higher precision (up to 15 on PHP 8.4 and 8.5), not `8`.'],
            ],
        ]);
    }
}
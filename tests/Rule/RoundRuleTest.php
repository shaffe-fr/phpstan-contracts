<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RoundFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class RoundRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'round.neon';
    }

    public function testRoundOfPhp84(): void
    {
        $this->assertOutcomes([
            RoundFixture::class => [
                'halfAwayFromZero' => [],
                'negativeHalfAwayFromZero' => [],
                'decimalPlaces' => [],
                'anIntIsOnlyConverted' => [],
                'explicitDefaultMode' => [],
                'explicitDefaultConstant' => [],
                'anotherEnumMode' => ['contracts.unsupported: The rounding mode `\RoundingMode::HalfEven` of round() is not supported'],
                'removalPercent' => [],
                'discountPercent' => [],

                'decimalPlacesBroken' => ['contracts.ensuresViolated: Counterexample:'],
                'discountPercentBroken' => ['contracts.ensuresViolated: Counterexample:'],

                'variablePrecision' => ['contracts.unsupported: The precision of round() must be an integer literal from 0 to 15, not `$places`.'],
                'roundingMode' => ['contracts.unsupported: The rounding mode `PHP_ROUND_HALF_EVEN` of round() is not supported: only the default mode, half away from zero, is modelled. Leave the mode out, or write PHP_ROUND_HALF_UP or RoundingMode::HalfAwayFromZero.'],
                'tooManyPlaces' => ['contracts.unsupported: The precision of round() must be an integer literal from 0 to 15, not `16`.'],
            ],
        ]);
    }
}
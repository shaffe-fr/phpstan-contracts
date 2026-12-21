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
                'removalPercent' => [],
                'discountPercent' => [],

                'decimalPlacesBroken' => ['contracts.ensuresViolated: Counterexample:'],
                'discountPercentBroken' => ['contracts.ensuresViolated: Counterexample:'],

                'variablePrecision' => ['contracts.unsupported: The precision of round() must be an integer literal from 0 to 15, not `$places`.'],
                'roundingMode' => ['contracts.unsupported: round() is only supported with one or two arguments: the default rounding mode, half away from zero, is the only one modelled.'],
                'tooManyPlaces' => ['contracts.unsupported: The precision of round() must be an integer literal from 0 to 15, not `16`.'],
            ],
        ]);
    }
}
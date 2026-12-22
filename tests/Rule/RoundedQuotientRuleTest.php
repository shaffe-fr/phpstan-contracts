<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RoundedQuotientFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class RoundedQuotientRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'default.neon';
    }

    public function testRoundedQuotients(): void
    {
        $this->assertOutcomes([
            RoundedQuotientFixture::class => [
                'pageCount' => [],
                'floorOfNegatives' => [],
                'ceilOfNegatives' => [],
                'aNegativeDivisor' => [],
                'theCastAloneTruncates' => [],
                'upToTwoToThe53' => [],
                'aFloatOperandIsDividedAsBefore' => [],
                'pageCountBroken' => ['contracts.ensuresViolated: Counterexample:'],
                'beyondTwoToThe53' => ['contracts.inexactQuotient: `(int) ceil($a / 3)` can be off by one or more: PHP divides two ints as floats, which is only exact enough while both are between -2 ** 53 and 2 ** 53. Bound them, or use intdiv().'],
                'unboundedOperands' => ['contracts.inexactQuotient: `(int) floor($a / 3)` can be off by one or more'],
                'aDivisorThatCanBeZero' => ['contracts.divisionByZero: `$a / $b`'],
                'theFloatIsKept' => ['contracts.unsupported: cast it at once, as in (int) ceil($a / $b)'],
                'roundIsNotSupported' => ['contracts.unsupported: The "/" operator on two ints'],
            ],
        ]);
    }
}

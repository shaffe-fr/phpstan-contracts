<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\MapForeachFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class MapForeachRuleTest extends RuleFixtureTestCase
{
    public function testForeachOverAMap(): void
    {
        $this->assertOutcomes([
            MapForeachFixture::class => [
                'vatTotal' => [],
                'totalOfTheValues' => [],
                'valueOfTheFirstKey' => [],
                'builtInTheMethod' => [],
                'writesDoNotAddIterations' => [],

                'totalOfTheValuesBroken' => ['contracts.ensuresViolated: Counterexample: $amounts = '],
                'keyOfAPlainStringArray' => ['contracts.intKey: The keys of $amounts can be strings that PHP stores as ints, such as \'5\', and foreach then gives $label an int, not a string. Declare the keys non-decimal-int-string, or a union of string literals, or iterate the values only, with foreach ($amounts as $amount), in iteration 1 (key 0) of the foreach at line 77. Counterexample: $amounts = ['],
                'withoutABound' => ['contracts.loopBound: The proof unrolls this foreach up to 10 iterations, and $amounts can have more.'],
            ],
        ]);
    }
}
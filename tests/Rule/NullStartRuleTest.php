<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\NullStartFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class NullStartRuleTest extends RuleFixtureTestCase
{
    public function testAVariableThatStartsAsNullGetsItsTypeFromTheOtherValuesItReceives(): void
    {
        $infer = 'contracts.unsupported: Cannot infer a type for $%s from null; assign a value of the type it will hold, or give a nullable parameter.';
        $this->assertOutcomes([
            NullStartFixture::class => [
                'cheapest' => [],
                'cheapestBroken' => ['contracts.ensuresViolated: Counterexample: $prices = ['],
                'anyLength' => [],
                'needsAnInvariant' => ['contracts.loopBound: and knows only the type of $found when it starts.'],
                'otherConditions' => [],
                'withoutALoop' => [],
                'nullInEachBranch' => [],
                'anObject' => [],
                'throughACall' => [],
                'orNull' => [],

                'mayBeNullAtTheEnd' => ['contracts.unsupported: got ?int, which may be null here'],
                'neverGetsAValue' => [sprintf($infer, 'x')],
                'twoTypes' => ['contracts.unsupported: Cannot use a bool where a ?int is expected.'],
                'refusedBeforeTheType' => [sprintf($infer, 'x') . ' Its type was looked for in the other values that it receives, up to: Call to strrev() is not part of the verified subset'],
                'refusedInTheSkippedPart' => ['contracts.unsupported: Call to strrev() is not part of the verified subset'],
                'appendsAfterTheCheckForNull' => ['contracts.unsupported: Appending to $list, which can be null elsewhere in the method, is not supported: after the check for null, the extension does not know whether the method built this list'],
                'onlyAnEmptyList' => [sprintf($infer, 'list') . ' Its type was looked for in the other values that it receives, up to: the array{} assigned to $list has no type of its own.'],
            ],
        ]);
    }

    public function testWhatIsProvenHoldsInPhp(): void
    {
        mt_srand(11);
        for ($run = 0; $run < 300; ++$run) {
            $prices = [];
            for ($i = mt_rand(0, 4); $i > 0; --$i) {
                $prices[] = mt_rand(0, 9);
            }
            self::assertSame($prices === [] ? null : min($prices), NullStartFixture::cheapest($prices));
            $few = array_slice([...$prices, 5], 0, 3);
            self::assertSame(max($few) - min($few) + $few[0], NullStartFixture::otherConditions($few));
            self::assertGreaterThanOrEqual(0, NullStartFixture::anyLength($prices));
            self::assertSame($run - 150, NullStartFixture::throughACall($run - 150));
        }
        foreach ([[true, true, 'a'], [true, false, 'a'], [false, true, 'b'], [false, false, null]] as [$a, $b, $label]) {
            self::assertSame($label, NullStartFixture::withoutALoop($a, $b));
            self::assertSame($a ? 1 : 2, NullStartFixture::nullInEachBranch($a));
        }
    }
}

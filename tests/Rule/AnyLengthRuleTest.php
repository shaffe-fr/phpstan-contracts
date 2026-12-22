<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use InvalidArgumentException;
use PhpstanContracts\Tests\Fixtures\AnyLengthFixture;
use PhpstanContracts\Tests\Fixtures\AnyLengthRefusedFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A loop over a list that nothing bounds is proven through one arbitrary iteration, or is unrolled and reported.
 */
final class AnyLengthRuleTest extends RuleFixtureTestCase
{
    public function testLoopsProvenForEveryLength(): void
    {
        $this->assertOutcomes([
            AnyLengthFixture::class => [
                'positionOf' => [],
                'firstNegativeByKey' => [],
                'negative' => [],
                'leavesWithBreak' => [],
                'leavesTwoLoops' => [],
                'throwsFromTheBody' => [],
                'sevenOrFive' => [],
                'callsALoopInACondition' => [],
                'buildsAList' => [],
                'boundedAndUnbounded' => [],
            ],
        ]);
    }

    public function testLoopsThatOneIterationDoesNotProve(): void
    {
        $bound = 'contracts.loopBound: The proof unrolls this foreach up to 10 iterations, and $amounts can have more.';
        $refuted = 'contracts.ensuresViolated: Counterexample: $amounts = ';
        $this->assertOutcomes([
            AnyLengthRefusedFixture::class => [
                'onlyTheEmptyList' => ['contracts.ensuresViolated: Counterexample: $amounts = [] => $result = 0'],
                // The second iteration always returns, so the unrolling covers every list.
                'onlyTheSecondIteration' => [$refuted],
                'onlyTheTwelfthIteration' => ['contracts.loopBound: otherwise raise contracts.loopUnroll. The proof for a list of any length failed. It takes one iteration on its own, and knows only the type of $count when it starts. Counterexample: '],
                'onlyAfterTheLoop' => [$refuted, $bound],
                'onlyAfterAContinue' => [$refuted, $bound],
                'onlyAfterABreak' => [$refuted, $bound],
                'anotherTypeAfterABreak' => [$refuted],
                'theKeyAfterTheLoop' => [$refuted, $bound],
                'overflowsWithoutReturning' => ['contracts.overflow: Counterexample: $amounts = ', $bound],
                'overflowInACallee' => [],
                'callsAnOverflow' => ['contracts.overflow: in the call to ', $bound],
                'writtenByTheInnerLoop' => [$refuted, $bound, 'contracts.loopBound: and $others can have more.'],
                'returnsWhereItMustThrow' => ['contracts.throwsViolated: Counterexample: $amounts = ', $bound],
                'needsAnInvariant' => ['contracts.loopBound: The proof for a list of any length failed. It takes one iteration on its own, and knows only the type of $total when it starts.'],
                'needsEveryKey' => [$bound],
            ],
        ]);
    }

    /**
     * What is proven for every length holds in PHP on lists far beyond the unrolling.
     */
    public function testWhatIsProvenHoldsInPhp(): void
    {
        mt_srand(7);
        for ($run = 0; $run < 400; ++$run) {
            $list = [];
            for ($i = mt_rand(0, 60); $i > 0; --$i) {
                $list[] = mt_rand(-2, 12);
            }
            $others = array_slice($list, 0, intdiv(count($list), 3));

            $position = AnyLengthFixture::positionOf($list, 7);
            self::assertSame(array_search(7, $list, true), $position === -1 ? false : $position);
            $first = AnyLengthFixture::firstNegativeByKey($list, array_reverse(array_keys($list)));
            self::assertTrue($first === null || $first < 0);
            self::assertContains(AnyLengthFixture::leavesWithBreak($list), [0, 2]);
            self::assertContains(AnyLengthFixture::leavesTwoLoops($list, $others), [0, 1, 2]);
            self::assertSame(5, AnyLengthFixture::callsALoopInACondition($list));
            self::assertSame($list === [], $list === [] && AnyLengthFixture::buildsAList($list) === []);
            self::assertContains(AnyLengthFixture::boundedAndUnbounded(array_slice($list, 0, 3), $list), [0, 1, 2, 3]);
            try {
                self::assertSame(0, AnyLengthFixture::throwsFromTheBody($list));
            } catch (InvalidArgumentException) {
                self::assertNotSame([], array_filter($list, static fn (int $amount): bool => $amount < 0));
            }
        }
    }
}

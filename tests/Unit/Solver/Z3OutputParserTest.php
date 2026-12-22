<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Solver;

use PhpstanContracts\Solver\SolverFailure;
use PhpstanContracts\Solver\SolverResult;
use PhpstanContracts\Solver\UnknownReason;
use PhpstanContracts\Solver\Verdict;
use PhpstanContracts\Solver\Z3OutputParser;
use PHPUnit\Framework\TestCase;

final class Z3OutputParserTest extends TestCase
{
    /** A model that Z3 prints on several lines: the process can be killed after any of them. */
    private const OUTPUT = "@@0\nsat\n@@1\nunsat\n@@2\nsat\n((x@1 (let ((a!1 5))\n  (+ a!1 1)))\n (y@1 2))\n";

    public function testAnOutputCutAnywhereGivesOnlyTheAnswersThatAreCertain(): void
    {
        for ($length = 0; $length <= strlen(self::OUTPUT); ++$length) {
            $results = (new Z3OutputParser())->parse(substr(self::OUTPUT, 0, $length), 3, [], true, true);

            self::assertCount(3, $results);
            self::assertContains($results[0]->verdict, [Verdict::Sat, Verdict::Unknown]);
            self::assertContains($results[1]->verdict, [Verdict::Unsat, Verdict::Unknown]);
            self::assertSame(Verdict::Unknown, $results[2]->verdict, 'the last model may be unfinished');
            foreach ($results as $result) {
                self::assertSame($result->verdict === Verdict::Unknown ? UnknownReason::Budget : null, $result->reason);
            }
        }
    }

    public function testAWholeOutputWithAModelThatCannotBeReadIsAFailureOfTheSolver(): void
    {
        self::assertSame(
            [Verdict::Sat, Verdict::Unsat, Verdict::Sat],
            array_map(static fn (SolverResult $result): Verdict => $result->verdict, (new Z3OutputParser())->parse(self::OUTPUT, 3)),
        );

        $this->expectException(SolverFailure::class);
        $this->expectExceptionMessage('Z3 printed a model that cannot be read: sat');
        (new Z3OutputParser())->parse("@@0\nsat\n((x@1 (- 5)\n", 1);
    }
}

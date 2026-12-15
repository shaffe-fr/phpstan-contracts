<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Solver;

use PhpstanContracts\Solver\CaseSplit;
use PhpstanContracts\Solver\SplitCase;
use PHPUnit\Framework\TestCase;

final class CaseSplitTest extends TestCase
{
    public function testEachLengthUpToTheBoundIsACaseAndOneCaseHoldsTheRest(): void
    {
        $cases = CaseSplit::cases('(List_Int_len l@1)', 2);

        self::assertNotNull($cases);
        self::assertSame(
            [
                '(assert (= (List_Int_len l@1) 0))',
                '(assert (= (List_Int_len l@1) 1))',
                '(assert (= (List_Int_len l@1) 2))',
                '(assert (or (< (List_Int_len l@1) 0) (> (List_Int_len l@1) 2)))',
            ],
            array_map(static fn ($case): string => $case->assertion, $cases),
        );
        self::assertSame([0, 1, 2, null], array_map(static fn ($case): ?int => $case->length, $cases));
        self::assertSame(['0', '1', '2', 'outside 0..2'], array_map(static fn ($case): string => $case->description, $cases));
    }

    public function testAboveTenTheLengthsFromTenToTheBoundShareOneCase(): void
    {
        $cases = CaseSplit::cases('LEN', 20);

        self::assertNotNull($cases);
        self::assertCount(CaseSplit::MAXIMUM_CASES, $cases);
        self::assertSame('(assert (= LEN 9))', $cases[9]->assertion);
        self::assertSame('(assert (and (>= LEN 10) (<= LEN 20)))', $cases[10]->assertion);
        self::assertSame('(assert (or (< LEN 0) (> LEN 20)))', $cases[11]->assertion);
        self::assertSame([...range(0, 9), null, null], array_map(static fn ($case): ?int => $case->length, $cases));
        self::assertSame(
            [...array_map(strval(...), range(0, 9)), '10..20', 'outside 0..20'],
            array_map(static fn ($case): string => $case->description, $cases),
        );
    }

    public function testTheCasesArePairwiseDisjointAndCoverEveryLength(): void
    {
        foreach ([0, 1, 5, 9, 10, 11, 12, 20, 100] as $bound) {
            $cases = CaseSplit::cases('LEN', $bound);
            self::assertNotNull($cases, 'bound ' . $bound);

            // The assertions themselves, read as PHP: every integer falls in exactly one.
            foreach (range(-3, $bound + 5) as $length) {
                $hits = count(array_filter($cases, static fn (SplitCase $case): bool => self::holds($case->assertion, $length)));
                self::assertSame(1, $hits, sprintf('bound %d, length %d', $bound, $length));
            }
        }
    }

    public function testASplitNeverHasMoreThanTwelveCases(): void
    {
        self::assertCount(12, CaseSplit::cases('LEN', 10) ?? []);
        foreach ([11, 12, 20, 100, 10_000] as $bound) {
            self::assertCount(CaseSplit::MAXIMUM_CASES, CaseSplit::cases('LEN', $bound) ?? [], 'bound ' . $bound);
        }
        self::assertNull(CaseSplit::cases('LEN', -1));
    }

    /**
     * What an assertion of a case says of `LEN`, for the three forms a case can take, and a failure
     * for any other: a new form must be added here before the partition can be trusted.
     */
    private static function holds(string $assertion, int $length): bool
    {
        if (preg_match('/^\(assert \(= LEN (\d+)\)\)$/', $assertion, $match) === 1) {
            return $length === (int) $match[1];
        }
        if (preg_match('/^\(assert \(and \(>= LEN (\d+)\) \(<= LEN (\d+)\)\)\)$/', $assertion, $match) === 1) {
            return $length >= (int) $match[1] && $length <= (int) $match[2];
        }
        if (preg_match('/^\(assert \(or \(< LEN 0\) \(> LEN (\d+)\)\)\)$/', $assertion, $match) === 1) {
            return $length < 0 || $length > (int) $match[1];
        }
        self::fail('Unexpected form of a case: ' . $assertion);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * The postcondition of {@see SplitRefutedFixture} over a list of up to 12 lines: more lengths than a
 * split has cases, so the lengths from 10 share one. The main script and its retry do not find the
 * counterexample in time, and the case of one short length does.
 */
final class SplitRefutedLongListFixture
{
    /**
     * The floors lose what is left of each line, so the sum is not the discount.
     *
     * @param int<0, 10000000> $totalDiscount
     * @param non-empty-list<int<0, 10000000>> $lineTotals
     * @return list<int>
     */
    #[Requires('count($lineTotals) <= 12')]
    #[Requires('$totalDiscount <= array_sum($lineTotals)')]
    #[Requires('array_sum($lineTotals) >= 1')]
    #[Ensures('array_sum($result) === $totalDiscount')]
    public static function sumIsExact(int $totalDiscount, array $lineTotals): array
    {
        $subtotal = array_sum($lineTotals);
        $parts = [];
        foreach ($lineTotals as $lineTotal) {
            $parts[] = intdiv($totalDiscount * $lineTotal, $subtotal);
        }

        return $parts;
    }
}

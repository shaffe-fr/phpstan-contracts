<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * all() and count_if() over the keys of a list, in contracts.
 */
final class OverKeysFixture
{
    /**
     * No line is discounted beyond its own amount.
     *
     * @param list<int<0, 1000000>> $lineTotals
     * @param int<0, 100> $percent
     * @return list<int>
     */
    #[Requires('count($lineTotals) <= 5')]
    #[Ensures('count($result) === count($lineTotals)')]
    #[Ensures('all($result, fn (int $i): bool => $result[$i] >= 0 && $result[$i] <= $lineTotals[$i])')]
    public static function discountEachLine(array $lineTotals, int $percent): array
    {
        $parts = [];
        foreach ($lineTotals as $lineTotal) {
            $parts[] = intdiv($lineTotal * $percent, 100);
        }

        return $parts;
    }

    /**
     * @param list<int<0, 1000000>> $lineTotals
     * @param int<0, 100> $percent
     * @return list<int>
     */
    #[Requires('count($lineTotals) <= 5')]
    #[Ensures('count($result) === count($lineTotals)')]
    #[Ensures('all($result, fn (int $i): bool => $result[$i] <= $lineTotals[$i])')]
    public static function discountEachLineBroken(array $lineTotals, int $percent): array
    {
        $parts = [];
        foreach ($lineTotals as $lineTotal) {
            $parts[] = intdiv($lineTotal * $percent, 100) + 1;
        }

        return $parts;
    }

    /**
     * @param list<int<-1000, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 4')]
    #[Ensures('$result === count_if($amounts, fn (int $i): bool => $amounts[$i] < 0)')]
    public static function negatives(array $amounts): int
    {
        $count = 0;
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param list<int<-1000, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 4')]
    #[Ensures('$result === count_if($amounts, fn (int $i): bool => $amounts[$i] < 0)')]
    public static function negativesBroken(array $amounts): int
    {
        $count = 0;
        foreach ($amounts as $amount) {
            if ($amount <= 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * A precondition with all(): every amount is positive, so the sum is.
     *
     * @param list<int<-1000, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 6')]
    #[Requires('all($amounts, fn (int $i): bool => $amounts[$i] > 0)')]
    #[Ensures('implies(count($amounts) > 0, $result > 0)')]
    public static function sumOfPositives(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
        }

        return $total;
    }

    /**
     * A negated all() in a precondition: some amount is not positive. Without a bound on the list, the expansion
     * would not cover every key, and the proof would assume something PHP does not say.
     *
     * @param list<int<-1000, 1000>> $amounts
     */
    #[Requires('!all($amounts, fn (int $i): bool => $amounts[$i] > 0)')]
    #[Ensures('count($amounts) > 0')]
    public static function someAmountIsNotPositive(array $amounts): int
    {
        return 1;
    }

    /**
     * count_if() in a precondition: at most two negative amounts, with a list that may be longer than the expansion.
     *
     * @param list<int<-1000, 1000>> $amounts
     */
    #[Requires('count_if($amounts, fn (int $i): bool => $amounts[$i] < 0) <= 2')]
    #[Pure]
    public static function fewNegatives(array $amounts): int
    {
        return 1;
    }

    /**
     * @param list<int> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('all($amounts, fn (int $i): bool => $amounts[$i + 1] >= 0)')]
    public static function readsPastTheEnd(array $amounts): int
    {
        return 1;
    }

    /**
     * @param list<int> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('all($amounts, fn ($i) => count_if($amounts, fn ($j) => $amounts[$j] === $amounts[$i]) >= 1)')]
    public static function nested(array $amounts): int
    {
        return 1;
    }

    /**
     * @param list<int> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('all($amounts, $amounts)')]
    public static function notAnArrowFunction(array $amounts): int
    {
        return 1;
    }

    /**
     * @param array<string, int> $prices
     */
    #[Requires('count($prices) <= 3')]
    #[Ensures('all($prices, fn (int $i): bool => true)')]
    public static function onAMap(array $prices): int
    {
        return 1;
    }

    /**
     * @param list<int> $amounts
     */
    #[Pure]
    public static function inTheBody(array $amounts): bool
    {
        return all($amounts, fn (int $i): bool => $amounts[$i] > 0);
    }

    /**
     * @param list<int> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('all([], fn (int $i): bool => false) && count_if([], fn (int $i): bool => true) === 0')]
    public static function onTheEmptyList(array $amounts): int
    {
        return 1;
    }
}


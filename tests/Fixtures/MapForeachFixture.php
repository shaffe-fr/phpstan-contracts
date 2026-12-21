<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * foreach over an array<string, V> or an array<int, V>, in the order PHP iterates it: the order the keys were inserted.
 */
final class MapForeachFixture
{
    /**
     * VAT rounded once per rate, then summed.
     *
     * @param array<non-decimal-int-string, int<0, 100000000>> $basesByRate
     * @param array<non-decimal-int-string, int<0, 10000>> $bpByRate
     */
    #[Requires('count($basesByRate) <= 4')]
    #[Ensures('$result >= 0')]
    public static function vatTotal(array $basesByRate, array $bpByRate): int
    {
        $total = 0;
        foreach ($basesByRate as $rate => $base) {
            $total += intdiv($base * ($bpByRate[$rate] ?? 0) + 5000, 10000);
        }

        return $total;
    }

    /**
     * The values only: the keys may be strings that PHP stores as ints, which does not matter here.
     *
     * @param array<string, int<0, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 5')]
    #[Ensures('$result >= 0 && $result <= 5000')]
    #[Ensures('implies(count($amounts) === 0, $result === 0)')]
    public static function totalOfTheValues(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
        }

        return $total;
    }

    /**
     * @param array<string, int<0, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 5')]
    #[Ensures('$result >= 1')]
    public static function totalOfTheValuesBroken(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
        }

        return $total;
    }

    /**
     * The key of a plain string-keyed array can be an int at run time: '5' is stored as 5.
     *
     * @param array<string, int> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Pure]
    public static function keyOfAPlainStringArray(array $amounts): int
    {
        $found = 0;
        foreach ($amounts as $label => $amount) {
            if ($label === 'x') {
                $found = 1;
            }
        }

        return $found;
    }

    /**
     * The keys come back in insertion order, each with its own value.
     *
     * @param array<int, int<0, 100>> $stock
     */
    #[Requires('count($stock) <= 4')]
    #[Ensures('implies(array_key_exists($first, $stock), $result === $stock[$first])')]
    #[Ensures('implies(!array_key_exists($first, $stock), $result === -1)')]
    public static function valueOfTheFirstKey(array $stock, int $first): int
    {
        foreach ($stock as $sku => $quantity) {
            if ($sku === $first) {
                return $quantity;
            }
        }

        return -1;
    }

    /**
     * A map built in the method: the loop sees the keys in the order they were written.
     *
     * @return list<int>
     */
    #[Requires('$a !== $b')]
    #[Ensures('$result === [$a, $b]')]
    public static function builtInTheMethod(int $a, int $b): array
    {
        $prices = [];
        $prices[$a] = 10;
        $prices[$b] = 20;
        $keys = [];
        foreach ($prices as $key => $price) {
            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Writing to the map in the loop does not change what the loop visits.
     */
    #[Requires('$a !== $b')]
    #[Ensures('$result === 1')]
    public static function writesDoNotAddIterations(int $a, int $b): int
    {
        $prices = [];
        $prices[$a] = 10;
        $visits = 0;
        foreach ($prices as $price) {
            $prices[$b] = 1;
            $visits++;
        }

        return $visits;
    }
    /**
     * @param array<string, int> $amounts
     */
    #[Ensures('$result >= 0')]
    public static function withoutABound(array $amounts): int
    {
        $count = 0;
        foreach ($amounts as $amount) {
            $count++;
        }

        return $count;
    }
}

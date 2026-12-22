<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Variables that start as null and get their type from a later assignment.
 */
final class NullStartFixture
{
    /** @param list<int<0, 1000>> $prices */
    #[Requires('count($prices) <= 4')]
    #[Ensures('($result === null) === (count($prices) === 0)')]
    #[Ensures('$result === null || all($prices, fn (int $i): bool => $prices[$i] >= $result)')]
    #[Ensures('$result === null || in_array($result, $prices, true)')]
    public static function cheapest(array $prices): ?int
    {
        $best = null;
        foreach ($prices as $price) {
            if ($best === null || $price < $best) {
                $best = $price;
            }
        }

        return $best;
    }

    /** @param list<int<0, 1000>> $prices */
    #[Requires('count($prices) <= 4')]
    #[Ensures('$result === null || all($prices, fn (int $i): bool => $prices[$i] >= $result)')]
    public static function cheapestBroken(array $prices): ?int
    {
        $best = null;
        foreach ($prices as $price) {
            if ($best === null || $price > $best) {
                $best = $price;
            }
        }

        return $best;
    }

    /** @param list<int> $amounts */
    #[Ensures('$result >= 0')]
    public static function anyLength(array $amounts): int
    {
        $previous = null;
        foreach ($amounts as $amount) {
            if ($previous !== null && $amount === $previous && $amount > 0) {
                return $amount;
            }
            $previous = $amount;
        }

        return 0;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === null || $result < 0')]
    public static function needsAnInvariant(array $amounts): ?int
    {
        $found = null;
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                $found = $amount;
                break;
            }
        }

        return $found;
    }

    /** @param list<int<0, 1000>> $prices */
    #[Requires('count($prices) >= 1 && count($prices) <= 3')]
    #[Ensures('$result >= 0')]
    public static function otherConditions(array $prices): int
    {
        $low = null;
        $high = null;
        $last = null;
        foreach ($prices as $price) {
            $low = $low !== null && $low <= $price ? $low : $price;
            $high = match (true) {
                $high === null => $price,
                $high < $price => $price,
                default => $high,
            };
            $last ??= $price;
        }

        return ($high ?? 0) - ($low ?? 0) + ($last ?? 0);
    }

    #[Ensures('$result === ($a ? "a" : ($b ? "b" : null))')]
    public static function withoutALoop(bool $a, bool $b): ?string
    {
        $label = null;
        if ($a) {
            $label = 'a';
        } elseif ($label === null && $b) {
            $label = 'b';
        }

        return $label;
    }

    #[Ensures('$result === ($a ? 1 : 2)')]
    public static function nullInEachBranch(bool $a): int
    {
        if ($a) {
            $x = null;
        } else {
            $x = null;
        }
        if ($x === null) {
            $x = $a ? 1 : 2;
        }

        return $x;
    }

    /** @param list<Point> $points */
    #[Requires('count($points) <= 3')]
    #[Ensures('$result === null || $result->x >= 10')]
    public static function anObject(array $points): ?Point
    {
        $match = null;
        foreach ($points as $point) {
            if ($point->x < 10) {
                continue;
            }
            if ($match !== null && $match->x <= $point->x) {
                continue;
            }
            $match = $point;
        }

        return $match;
    }

    #[Ensures('$result === $a')]
    public static function throughACall(int $a): int
    {
        $first = self::orNull($a > 0, $a);
        $second = self::orNull($a <= 0, $a);

        return $first ?? $second ?? 0;
    }

    private static function orNull(bool $keep, int $a): ?int
    {
        $kept = null;
        if ($keep) {
            $kept = $a;
        }

        return $kept;
    }

    #[Pure]
    public static function mayBeNullAtTheEnd(bool $a): int
    {
        $x = null;
        if ($a) {
            $x = 1;
        }

        return $x + 1;
    }

    #[Pure]
    public static function neverGetsAValue(): ?int
    {
        $x = null;

        return $x;
    }

    /** @param list<int> $amounts */
    #[Pure]
    public static function twoTypes(array $amounts): ?int
    {
        $x = null;
        foreach ($amounts as $amount) {
            $x = $amount > 0 ? $amount : null;
            $x = $amount === 3;
        }

        return 1;
    }

    /** @param list<int> $amounts */
    #[Pure]
    public static function refusedBeforeTheType(array $amounts): ?int
    {
        $x = null;
        $y = \strrev('abc');
        $x = 1;

        return $x;
    }

    /** What only a null can skip is still refused once the type is known. */
    #[Pure]
    public static function refusedInTheSkippedPart(int $a): ?int
    {
        $x = null;
        if ($x === null || \strrev('abc') === 'cba') {
            $x = $a;
        }

        return $x;
    }

    #[Pure]
    public static function appendsAfterTheCheckForNull(int $a): int
    {
        $list = null;
        if ($a > 0) {
            $list = [1];
        }
        if ($list !== null) {
            $list[] = 2;
        }

        return $list === null ? 0 : count($list);
    }

    #[Pure]
    public static function onlyAnEmptyList(bool $a): int
    {
        $list = null;
        if ($a) {
            $list = [];
        }

        return $list === null ? 0 : 1;
    }
}

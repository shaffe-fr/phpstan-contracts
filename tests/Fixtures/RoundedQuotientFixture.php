<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Two ints divided with `/` and cast to int at once, rounded up, down or toward zero.
 */
final class RoundedQuotientFixture
{
    /**
     * @param int<0, 1000000> $items
     * @param int<1, 500> $perPage
     */
    #[Ensures('$result * $perPage >= $items')]
    #[Ensures('$items === 0 || ($result - 1) * $perPage < $items')]
    public static function pageCount(int $items, int $perPage): int
    {
        return (int) ceil($items / $perPage);
    }

    /**
     * @param int<0, 1000000> $items
     * @param int<1, 500> $perPage
     */
    #[Ensures('$result * $perPage >= $items')]
    public static function pageCountBroken(int $items, int $perPage): int
    {
        return (int) floor($items / $perPage);
    }

    /**
     * @param int<-1000000, 1000000> $cents
     */
    #[Ensures('$result * 100 <= $cents && $cents < ($result + 1) * 100')]
    public static function floorOfNegatives(int $cents): int
    {
        return (int) \floor($cents / 100);
    }

    /**
     * @param int<-1000000, 1000000> $cents
     */
    #[Ensures('($result - 1) * 100 < $cents && $cents <= $result * 100')]
    public static function ceilOfNegatives(int $cents): int
    {
        return (int) ceil($cents / 100);
    }

    /**
     * @param int<-1000000, 1000000> $cents
     */
    #[Ensures('$result === -((int) floor($cents / 7))')]
    public static function aNegativeDivisor(int $cents): int
    {
        return (int) ceil($cents / -7);
    }

    /**
     * @param int<-1000000, 1000000> $a
     * @param int<1, 1000> $b
     */
    #[Ensures('$result === intdiv($a, $b)')]
    public static function theCastAloneTruncates(int $a, int $b): int
    {
        return (int) ($a / $b);
    }

    /**
     * @param int<-9007199254740992, 9007199254740992> $a
     */
    #[Ensures('$result * 3 >= $a')]
    public static function upToTwoToThe53(int $a): int
    {
        return (int) ceil($a / 3);
    }

    /**
     * @param int<0, 9007199254740993> $a
     */
    #[Pure]
    public static function beyondTwoToThe53(int $a): int
    {
        return (int) ceil($a / 3);
    }

    #[Pure]
    public static function unboundedOperands(int $a): int
    {
        return (int) floor($a / 3);
    }

    /**
     * @param int<0, 100> $a
     * @param int<0, 100> $b
     */
    #[Pure]
    public static function aDivisorThatCanBeZero(int $a, int $b): int
    {
        return (int) ceil($a / $b);
    }

    #[Requires('$a >= 0.0 && $a <= 1000.0')]
    #[Ensures('$result >= 0')]
    public static function aFloatOperandIsDividedAsBefore(float $a): int
    {
        return (int) ceil($a / 2);
    }

    /**
     * @param int<0, 100> $a
     */
    #[Pure]
    public static function theFloatIsKept(int $a): float
    {
        return ceil($a / 3);
    }

    /**
     * @param int<0, 100> $a
     */
    #[Pure]
    public static function roundIsNotSupported(int $a): int
    {
        return (int) round($a / 3);
    }
}

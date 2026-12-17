<?php
declare(strict_types=1);
namespace PhpstanContracts\Examples\RealWorld;
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;
final class ExchangeRate
{
    /**
     * A rate given as an int or a float. The member decides how it is converted, and both are exact.
     */
    #[Requires('$rate > 0')]
    #[Ensures('$result > 0.0')]
    #[Ensures('implies(is_float($rate), $result === $rate)')]
    public static function normalizeRate(int|float $rate): float
    {
        if (is_int($rate)) {
            return (float) $rate;
        }
        return $rate;
    }
    /**
     * A margin added to a rate, given as an int or a float.
     */
    #[Requires('$rate > 0')]
    #[Ensures('$result >= $rate')]
    public static function withMargin(int|float $rate): float
    {
        return $rate + 0.5;
    }

    /**
     * Adding 0.5 does not always increase the rate: a large float is already too coarse to show it.
     */
    #[Requires('is_float($rate) && is_finite($rate) && $rate > 0')]
    #[Ensures('$result > $rate')]
    public static function withMarginBroken(int|float $rate): float
    {
        return $rate + 0.5;
    }
}

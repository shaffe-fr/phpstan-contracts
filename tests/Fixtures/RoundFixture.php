<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * round() as PHP 8.4 and 8.5 compute it, analysed with phpVersion set to 8.4 (tests/config/round.neon).
 */
final class RoundFixture
{
    #[Ensures('$result === 3.0')]
    public static function halfAwayFromZero(): float
    {
        return round(2.5);
    }

    #[Ensures('$result === -3.0')]
    public static function negativeHalfAwayFromZero(): float
    {
        return round(-2.5);
    }

    /**
     * 1.955 is 1.95499999999999996 in binary64, and PHP 8.4 still rounds it to 1.96.
     */
    #[Ensures('$result === 1.96')]
    public static function decimalPlaces(): float
    {
        return round(1.955, 2);
    }

    #[Ensures('$result === 1.95')]
    public static function decimalPlacesBroken(): float
    {
        return round(1.955, 2);
    }

    #[Ensures('$result === (float) $count')]
    public static function anIntIsOnlyConverted(int $count): float
    {
        return round($count, 2);
    }

    /**
     * The share of the rows a cleanup would remove, as a percentage with two decimals.
     */
    #[Requires('$ratio >= 0.0 && $ratio <= 1.0')]
    #[Ensures('$result >= 0.0 && $result <= 100.0')]
    public static function removalPercent(float $ratio): float
    {
        return round($ratio * 100, 2);
    }

    /**
     * A discount shown as a whole percentage.
     */
    #[Requires('$percent >= 0.0 && $percent <= 100.0')]
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function discountPercent(float $percent): int
    {
        return (int) round($percent);
    }

    #[Requires('$percent >= 0.0 && $percent <= 100.0')]
    #[Ensures('$result < 100')]
    public static function discountPercentBroken(float $percent): int
    {
        return (int) round($percent);
    }

    #[Ensures('$result === 0.0')]
    public static function variablePrecision(float $value, int $places): float
    {
        return round($value, $places);
    }

    #[Ensures('$result === 3.0')]
    public static function explicitDefaultMode(): float
    {
        return round(2.5, 0, \RoundingMode::HalfAwayFromZero);
    }

    #[Ensures('$result === -3.0')]
    public static function explicitDefaultConstant(): float
    {
        return round(-2.5, 0, PHP_ROUND_HALF_UP);
    }

    #[Ensures('$result === 0.0')]
    public static function anotherEnumMode(float $value): float
    {
        return round($value, 0, \RoundingMode::HalfEven);
    }

    #[Ensures('$result === 0.0')]
    public static function roundingMode(float $value): float
    {
        return round($value, 0, PHP_ROUND_HALF_EVEN);
    }

    #[Ensures('$result === 0.0')]
    public static function tooManyPlaces(float $value): float
    {
        return round($value, 16);
    }
}

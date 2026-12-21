<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

/**
 * Analysed for PHP 8.3 to 8.5 (tests/config/php83-to-85.neon): the three algorithms of round() at once.
 */
final class RoundAcrossVersions
{
    #[Ensures('$result === 3.0')]
    public static function halfAwayFromZero(): float
    {
        return round(2.5);
    }

    /**
     * PHP 8.3 first rounds 0.49999999999999994 + 0.5 to 1.0, so it returns 1.0; PHP 8.4 returns 0.0.
     */
    #[Ensures('$result === 0.0')]
    public static function belowAHalfOnPhp84Only(): float
    {
        return round(0.49999999999999994);
    }

    #[Ensures('$result === 0.0')]
    public static function eightPlacesOnPhp83(float $value): float
    {
        return round($value, 8);
    }
}
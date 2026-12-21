<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * Analysed for PHP 8.3 only (tests/config/php83.neon).
 */
final class RoundPhp83
{
    #[Requires('$ratio >= 0.0 && $ratio <= 1.0')]
    #[Ensures('$result >= 0.0 && $result <= 100.0')]
    public static function removalPercent(float $ratio): float
    {
        return round($ratio * 100, 2);
    }

    /**
     * 0.49999999999999994 + 0.5 is 1.0 in binary64, and PHP 8.3 rounds that sum down.
     */
    #[Ensures('$result === 1.0')]
    public static function nearlyAHalf(): float
    {
        return round(0.49999999999999994);
    }

    #[Ensures('$result === 0.0')]
    public static function nearlyAHalfBroken(): float
    {
        return round(0.49999999999999994);
    }

    #[Ensures('$result === 3.0')]
    public static function enumModeOnPhp83(): float
    {
        return round(2.5, 0, \RoundingMode::HalfAwayFromZero);
    }

    #[Ensures('$result === 3.0')]
    public static function constantModeOnPhp83(): float
    {
        return round(2.5, 0, \PHP_ROUND_HALF_UP);
    }
}

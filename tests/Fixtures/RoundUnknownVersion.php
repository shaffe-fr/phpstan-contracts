<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

/**
 * Analysed for PHP 8.3 to 8.6 (tests/config/php83-to-86.neon): 8.6 is not released, so its round() is not known.
 */
final class RoundUnknownVersion
{
    #[Ensures('$result === 3.0')]
    public static function halfAwayFromZero(): float
    {
        return round(2.5);
    }
}
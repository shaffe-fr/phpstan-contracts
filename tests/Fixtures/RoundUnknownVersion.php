<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

/**
 * Analysed for PHP 8.3 to 8.5 (tests/config/php83-to-85.neon): the round() of 8.3 is not modelled.
 */
final class RoundUnknownVersion
{
    #[Ensures('$result === 3.0')]
    public static function halfAwayFromZero(): float
    {
        return round(2.5);
    }
}
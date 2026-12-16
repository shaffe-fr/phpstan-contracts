<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Pure;

/**
 * A type alias whose definition PHPStan folds differently from PHP: every proof using the class is refused.
 *
 * @phpstan-type NegativeKeys key-of<PdcValues::NEG>
 */
final class PdcAliased
{
    /**
     * @param NegativeKeys $k
     */
    #[Pure]
    public static function pick(int $k): int
    {
        return $k;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Pure;

/** The method has no docblock: PHPStan gives it the PHPDoc of the method it overrides. */
final class PdcInherits extends PdcParent
{
    #[Pure]
    public static function pick(int $k): int
    {
        return $k;
    }
}

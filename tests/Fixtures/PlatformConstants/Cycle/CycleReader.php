<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants\Cycle;

use PhpstanContracts\Attribute\Ensures;

final class CycleReader
{
    #[Ensures('$result === 1')]
    public static function y(): int
    {
        return CycleA::Y;
    }
}

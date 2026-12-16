<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

abstract class PdcParent
{
    /**
     * @param key-of<PdcValues::NEG> $k
     */
    public static function pick(int $k): int
    {
        return 0;
    }
}

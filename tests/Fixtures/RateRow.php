<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

/**
 * A readonly data class that is a value of a map.
 */
final class RateRow
{
    public function __construct(
        /** @var int<0, 100> */
        public readonly int $rate,
    ) {
    }
}

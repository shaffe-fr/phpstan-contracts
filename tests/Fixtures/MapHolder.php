<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

/**
 * A readonly data class with a map property.
 */
final class MapHolder
{
    /**
     * @param array<string, int<0, 100>> $rates
     */
    public function __construct(
        public readonly array $rates,
    ) {
    }
}

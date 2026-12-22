<?php
declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * `===` between two input maps, under a 2 s timeout: with no assertion that the string keys are bytes (see
 * {@see \PhpstanContracts\Solver\ScriptRenderer}), Z3 decides it.
 */
final class MapIdentityShortTimeoutFixture
{
    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Requires('$rates === $other')]
    #[Ensures('count($rates) === count($other)')]
    public static function twoEqualMapsHaveTheSameCount(array $rates, array $other): int
    {
        return count($rates);
    }
}

<?php
declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * `===` between two input maps: a false answer can come back `unknown`, which is reported, never taken as a proof.
 */
final class MapIdentityUnknownFixture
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

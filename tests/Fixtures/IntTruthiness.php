<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * An int as a condition: true exactly when it is not 0.
 */
final class IntTruthiness
{
    /**
     * @param object{allow_custom_price: int} $code
     */
    #[Ensures('implies($result, $code->allow_custom_price === 0)')]
    public static function refusesCustomPrice(object $code, bool $hasCustomPrice): bool
    {
        return ! $code->allow_custom_price && $hasCustomPrice;
    }

    #[Ensures('$result === ($flag !== 0)')]
    public static function asACondition(int $flag): bool
    {
        if ($flag) {
            return true;
        }

        return false;
    }

    #[Ensures('$result === ($flag > 0)')]
    public static function negativeIsTrueToo(int $flag): bool
    {
        return $flag ? true : false;
    }

    #[Pure]
    public static function aFloatStaysRefused(float $x): bool
    {
        return !$x;
    }

    #[Pure]
    public static function aStringStaysRefused(string $s): bool
    {
        return !$s;
    }

    /**
     * @param int|false $position
     */
    #[Pure]
    public static function aUnionStaysRefused(int|false $position): bool
    {
        return !$position;
    }
}
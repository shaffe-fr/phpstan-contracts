<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

enum CumulationFailure
{
    case NotCumulativeWithCustomPrice;
    case NotCumulativeWithQuantityPrice;
}

/**
 * object{...} of PHPDoc: a row that a query returns, read only.
 */
final class ObjectShapeFixture
{
    private int $hidden = 0;

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    #[Ensures('implies($code->allow_custom_price === 1 && $code->allow_quantity_price === 1, $result === null)')]
    #[Ensures('implies(!$hasCustomPrice && !$hasQuantityPrice, $result === null)')]
    public static function cumulationFailure(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?CumulationFailure
    {
        if ($code->allow_custom_price === 0 && $hasCustomPrice) {
            return CumulationFailure::NotCumulativeWithCustomPrice;
        }
        if ($code->allow_quantity_price === 0 && $hasQuantityPrice) {
            return CumulationFailure::NotCumulativeWithQuantityPrice;
        }

        return null;
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    #[Ensures('implies($code->allow_custom_price === 1, $result === null)')]
    public static function cumulationFailureBroken(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?CumulationFailure
    {
        if ($code->allow_custom_price === 0 && $hasCustomPrice) {
            return CumulationFailure::NotCumulativeWithCustomPrice;
        }
        if ($code->allow_quantity_price === 0 && $hasQuantityPrice) {
            return CumulationFailure::NotCumulativeWithQuantityPrice;
        }

        return null;
    }

    /**
     * @param object{max_uses: ?int<0, 1000000>, used: int<0, 1000000>}|null $code
     */
    #[Ensures('implies($code === null, $result)')]
    public static function usesLeft(?object $code): bool
    {
        if ($code === null || $code->max_uses === null) {
            return true;
        }

        return $code->used < $code->max_uses;
    }

    /**
     * @param list<object{amount: int<0, 1000>}> $rows
     */
    #[Requires('count($rows) <= 3')]
    #[Ensures('$result >= 0 && $result <= 3000')]
    public static function totalOfTheRows(array $rows): int
    {
        $total = 0;
        foreach ($rows as $row) {
            $total += $row->amount;
        }

        return $total;
    }

    /**
     * @param object{amount: int} $row
     * @return object{amount: int}
     */
    #[Pure]
    public static function returned(object $row): object
    {
        return $row;
    }

    /**
     * @param object{amount: int, label?: string} $row
     */
    #[Pure]
    public static function optionalProperty(object $row): int
    {
        return $row->amount;
    }

    /**
     * @param object{rate: float} $row
     */
    #[Pure]
    public static function floatProperty(object $row): float
    {
        return $row->rate;
    }

    /**
     * @param object{amount: int} $a
     * @param object{amount: int} $b
     */
    #[Pure]
    public static function identity(object $a, object $b): bool
    {
        return $a === $b;
    }

    /**
     * @param object{amount: int} $row
     */
    #[Pure]
    public static function instanceOf(object $row): bool
    {
        return $row instanceof \stdClass;
    }

    /**
     * @param object{amount: int}|int $row
     */
    #[Pure]
    public static function inAUnion(object|int $row): int
    {
        return 1;
    }

    /**
     * The calling class has a private $hidden, which PHP reads instead when the object is an ObjectShapeFixture.
     *
     * @param object{hidden: int} $row
     */
    #[Pure]
    public static function shadowedByAPrivateProperty(object $row): int
    {
        return $row->hidden;
    }

    /**
     * @param object{amount: int} $row
     */
    #[Pure]
    public static function missingProperty(object $row): int
    {
        return $row->other;
    }
}

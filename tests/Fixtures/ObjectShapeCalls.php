<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

enum RowFailure
{
    case NotCumulativeWithCustomPrice;
    case NotCumulativeWithQuantityPrice;
}

/**
 * object{...} passed to a method whose body is translated in place: the callee reads the caller's row.
 */
final class ObjectShapeCalls
{
    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>, label: string} $code
     */
    #[Ensures('implies($code->allow_custom_price === 1 && $code->allow_quantity_price === 1, $result === null)')]
    public static function sameShape(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
    {
        return ObjectShapeCallee::failure($code, $hasCustomPrice, $hasQuantityPrice);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>, label: string, id: int} $code
     */
    #[Ensures('implies($code->allow_custom_price === 1 && $code->allow_quantity_price === 1, $result === null)')]
    public static function widerShape(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
    {
        return ObjectShapeCallee::failureOfTwoProperties($code, $hasCustomPrice, $hasQuantityPrice);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>, label: string, id: int} $code
     */
    #[Ensures('implies($code->allow_custom_price === 1, $result === null)')]
    public static function widerShapeBroken(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
    {
        return ObjectShapeCallee::failureOfTwoProperties($code, $hasCustomPrice, $hasQuantityPrice);
    }

    /**
     * @param list<object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>, label: string, id: int}> $codes
     */
    #[Requires('count($codes) <= 3')]
    #[Ensures('implies($result !== null, !$hasCustomPrice || !$hasQuantityPrice || count($codes) > 0)')]
    public static function firstFailure(array $codes, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
    {
        foreach ($codes as $code) {
            $failure = ObjectShapeCallee::failureOfTwoProperties($code, $hasCustomPrice, $hasQuantityPrice);
            if ($failure !== null) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, label: string} $code
     */
    #[Pure]
    public static function missingProperty(object $code): ?RowFailure
    {
        return ObjectShapeCallee::failureOfTwoProperties($code, true, true);
    }

    /**
     * @param object{allow_custom_price: int, allow_quantity_price: ?int} $code
     */
    #[Pure]
    public static function otherPropertyType(object $code): ?RowFailure
    {
        return ObjectShapeCallee::failureOfTwoProperties($code, true, true);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    #[Pure]
    public static function returnedByTheCallee(object $code): int
    {
        return ObjectShapeCallee::same($code)->allow_custom_price;
    }

    #[Pure]
    public static function notAnObjectShape(CartFlags $flags): ?RowFailure
    {
        return ObjectShapeCallee::failureOfTwoProperties($flags, true, true);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    #[Ensures('$result === $code->allow_custom_price')]
    public static function readByAShadowingCallee(object $code): int
    {
        return ObjectShapeShadowingCallee::read($code);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    #[Ensures('$result === null || $code->allow_custom_price === 0 || $code->allow_quantity_price === 0')]
    public static function toANullableParameter(object $code): ?RowFailure
    {
        return ObjectShapeCallee::failureOfANullable($code);
    }

    /**
     * @param object{a: int, b: int, c: int, d: int, e: int, f: int} $row
     * @return object{a: int, b: int, c: int, d: int, e: int, f: int}
     */
    #[Pure]
    public static function wideRowReturned(object $row): object
    {
        return $row;
    }
}

final readonly class CartFlags
{
    public function __construct(
        public int $allow_custom_price,
        public int $allow_quantity_price,
    ) {
    }
}

final class ObjectShapeCallee
{
    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>, label: string} $code
     */
    public static function failure(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
    {
        return self::failureOfTwoProperties($code, $hasCustomPrice, $hasQuantityPrice);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    public static function failureOfTwoProperties(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
    {
        if ($code->allow_custom_price === 0 && $hasCustomPrice) {
            return RowFailure::NotCumulativeWithCustomPrice;
        }
        if ($code->allow_quantity_price === 0 && $hasQuantityPrice) {
            return RowFailure::NotCumulativeWithQuantityPrice;
        }

        return null;
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>}|null $code
     */
    public static function failureOfANullable(?object $code): ?RowFailure
    {
        return $code === null ? null : self::failureOfTwoProperties($code, true, true);
    }

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     * @return object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>}
     */
    public static function same(object $code): object
    {
        return $code;
    }
}

/**
 * PHP reads this private property, not the row's, when the object is an instance of this class.
 */
class ObjectShapeShadowingCallee
{
    private int $allow_custom_price = 5;

    /**
     * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
     */
    public static function read(object $code): int
    {
        return $code->allow_custom_price;
    }
}

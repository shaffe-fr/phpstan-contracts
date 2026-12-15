<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Operations on a union, applied member by member as PHP promotes them, and the conversions of strings
 * to numbers, which stay rejected. `is_numeric()` is an exact predicate.
 */
final class UnionOperationsFixture
{
    #[Pure]
    public static function doublingOverflowsInTheIntMemberOnly(int|float $x): int|float
    {
        return $x * 2;
    }

    #[Pure]
    public static function doublingARangedIntMemberCannotOverflow(int|float $x): int|float
    {
        if (is_int($x) && ($x < -100 || $x > 100)) {
            return 0;
        }

        return $x * 2;
    }

    #[Pure]
    public static function aFloatMemberPromotesTheResultToFloat(int|float $x): float
    {
        if (is_int($x)) {
            return 0.5;
        }

        return $x + 0.5;
    }

    #[Requires('$x > -1000 && $x < 1000')]
    #[Ensures('is_float($result)')]
    public static function addingAFloatLiteralAlwaysGivesAFloat(int|float $x): int|float
    {
        return $x + 0.5;
    }

    #[Requires('$x > -1000 && $x < 1000')]
    #[Ensures('is_int($result) === is_int($x)')]
    public static function addingAnIntKeepsTheMemberType(int|float $x): int|float
    {
        return $x + 1;
    }

    #[Requires('$x > -1000 && $x < 1000')]
    #[Ensures('is_int($result)')]
    public static function addingAnIntKeepsTheMemberTypeIsNotAlwaysInt(int|float $x): int|float
    {
        return $x + 1;
    }

    #[Requires('$a > -1000 && $a < 1000 && $b > -1000 && $b < 1000')]
    #[Ensures('is_float($result) === (is_float($a) || is_float($b))')]
    public static function twoUnionsAreCombinedPairwise(int|float $a, int|float $b): int|float
    {
        return $a - $b;
    }

    #[Requires('$x > 0')]
    #[Ensures('$result > 0.0')]
    public static function aPositiveNumberIsAPositiveFloat(int|float $x): float
    {
        return (float) $x;
    }



    #[Pure]
    public static function comparingTwoUnions(int|float $a, int|float $b): bool
    {
        return $a < $b;
    }



    #[Ensures('$result === ($x === 1)')]
    public static function aFloatOneIsLooselyEqualToAnIntOne(int|float $x): bool
    {
        return $x == 1;
    }

    #[Requires('is_int($x)')]
    #[Ensures('$result === ($x === 1)')]
    public static function looseEqualityOfTheIntMember(int|float $x): bool
    {
        return $x == 1;
    }

    #[Requires('$d !== 0.0')]
    #[Pure]
    public static function aFloatDivisorIsNeverAnIntDivision(int|float $x, float $d): float
    {
        return $x / $d;
    }

    #[Pure]
    public static function aFloatDivisorCanBeZero(int|float $x, float $d): float
    {
        return $x / $d;
    }

    #[Pure]
    public static function anIntDividedByAnIntMemberIsRejected(int|float $x, int $d): int|float
    {
        return $x / $d;
    }

    #[Pure]
    public static function twoUnionsDividedAreRejected(int|float $x, int|float $d): int|float
    {
        return $x / $d;
    }

    #[Pure]
    public static function negatingAUnion(int|float $x): int|float
    {
        if (is_int($x) && $x === PHP_INT_MIN) {
            return 0;
        }

        return -$x;
    }

    #[Pure]
    public static function negatingTheIntMemberCanOverflow(int|float $x): int|float
    {
        return -$x;
    }

    #[Pure]
    public static function concatenatingAnIntOrAString(int|string $x): string
    {
        return $x . '!';
    }

    #[Ensures('str_ends_with($result, \'!\')')]
    public static function concatenationKeepsTheSuffix(int|string $x): string
    {
        return "$x!";
    }

    #[Pure]
    public static function castingAnIntOrAStringToString(int|string $x): string
    {
        return (string) $x;
    }

    #[Pure]
    public static function concatenatingAFloatMemberIsRejected(float|string $x): string
    {
        return $x . '!';
    }

    #[Pure]
    public static function castingAFloatMemberToIntCanBeInvalid(int|float $x): int
    {
        return (int) $x;
    }

    #[Requires('is_int($x) || ($x > -1000.0 && $x < 1000.0)')]
    #[Pure]
    public static function castingARangedNumberToInt(int|float $x): int
    {
        return (int) $x;
    }

    #[Pure]
    public static function theSquareRootOfANumber(int|float $x): float
    {
        return sqrt($x);
    }

    #[Pure]
    public static function theFloorOfANumber(int|float $x): float
    {
        return floor($x);
    }

    #[Pure]
    public static function theAbsoluteValueCanOverflow(int|float $x): int|float
    {
        return abs($x);
    }

    #[Requires('is_float($x) || ($x > -1000 && $x < 1000)')]
    #[Pure]
    public static function theAbsoluteValueOfARangedNumber(int|float $x): int|float
    {
        return abs($x);
    }

    #[Ensures('implies(is_int($x), $result === false)')]
    public static function anIntIsNeverNan(int|float $x): bool
    {
        return is_nan($x);
    }

    #[Ensures('$result === false')]
    public static function aFloatCanBeNan(int|float $x): bool
    {
        return is_nan($x);
    }

    #[Ensures('implies(is_int($x), $result === true)')]
    public static function anIntIsFinite(int|float $x): bool
    {
        return is_finite($x);
    }

    #[Ensures('implies(is_int($x), $result === false)')]
    public static function anIntIsNeverInfinite(int|float $x): bool
    {
        return is_infinite($x);
    }

    #[Pure]
    public static function aStringCastToFloatIsRejected(string $rate): float
    {
        return (float) $rate;
    }

    #[Pure]
    public static function aStringCastToIntIsRejected(string $rate): int
    {
        return (int) $rate;
    }

    #[Pure]
    public static function aStringInArithmeticIsRejected(string $rate): float
    {
        return $rate * 1.0;
    }

    #[Pure]
    public static function aStringInAnOrderingIsRejected(string $rate): bool
    {
        return $rate < 1;
    }

    #[Pure]
    public static function aNegatedStringIsRejected(string $rate): int|float
    {
        return -$rate;
    }

    #[Pure]
    public static function aNarrowedStringCastToFloatIsRejected(float|string $rate): float
    {
        if (is_string($rate)) {
            return (float) $rate;
        }

        return $rate;
    }

    #[Pure]
    public static function aNarrowedStringInTheSquareRootIsRejected(float|string $rate): float
    {
        if (is_string($rate)) {
            return sqrt($rate);
        }

        return sqrt($rate);
    }

    #[Pure]
    public static function aStringMemberInArithmeticNeedsNarrowing(float|string $rate): float
    {
        return $rate + 1.0;
    }

    #[Pure]
    public static function aStringMemberIsNotLooselyEqualToAnInt(int|string $x): bool
    {
        return $x == 5;
    }

    #[Pure]
    public static function aUnionComparedLooselyWithAStringIsRejected(int|float $x): bool
    {
        return $x == 'a';
    }

    #[Ensures('$result === is_numeric($code)')]
    public static function isNumericIsAnExactPredicate(string $code): bool
    {
        return is_numeric($code);
    }

    #[Ensures('$result === false')]
    public static function aStringCanBeNumeric(string $code): bool
    {
        return is_numeric($code);
    }

    #[Requires('$code === \'1e3\'')]
    #[Ensures('$result === true')]
    public static function anExponentIsNumeric(string $code): bool
    {
        return is_numeric($code);
    }

    #[Requires('$code === \'1e\'')]
    #[Ensures('$result === false')]
    public static function aBareExponentIsNotNumeric(string $code): bool
    {
        return is_numeric($code);
    }

    #[Requires('$code === \' 5 \'')]
    #[Ensures('$result === true')]
    public static function surroundingWhitespaceIsNumeric(string $code): bool
    {
        return is_numeric($code);
    }

    #[Requires('$code === \'0x1A\'')]
    #[Ensures('$result === false')]
    public static function aHexadecimalStringIsNotNumeric(string $code): bool
    {
        return is_numeric($code);
    }

    #[Ensures('$result === true')]
    public static function aNumberIsNumeric(int|float $x): bool
    {
        return is_numeric($x);
    }

    #[Requires('is_bool($x)')]
    #[Ensures('$result === false')]
    public static function aBoolIsNotNumeric(bool|int|string $x): bool
    {
        return is_numeric($x);
    }

    #[Requires('is_string($x)')]
    #[Ensures('$result === is_numeric($x)')]
    public static function theStringMemberOfAUnionIsTested(int|string $x): bool
    {
        return is_numeric($x);
    }

    #[Ensures('$result === ($x !== null && is_numeric($x))')]
    public static function aNullableStringIsTested(?string $x): bool
    {
        return is_numeric($x);
    }

    #[Pure]
    public static function anEnumIsNotNumeric(Suit $suit): bool
    {
        return is_numeric($suit);
    }

    /**
     * @param list<int> $items
     */
    #[Requires('is_float($x)')]
    #[Pure]
    public static function aNarrowedNeedleOfAnotherTypeIsRejected(int|float $x, array $items): bool
    {
        return in_array($x, $items, true);
    }

    /**
     * @param list<int> $items
     */
    #[Ensures('$result === false || count($items) > 0')]
    public static function aUnionNeedleIsOnlyFoundInANonEmptyList(int|float $x, array $items): bool
    {
        return in_array($x, $items, true);
    }


    /**
     * @param list<int> $items
     */
    #[Ensures('$result === false')]
    public static function aUnionNeedleCanBeFound(int|float $x, array $items): bool
    {
        return in_array($x, $items, true);
    }

    /**
     * @param list<int> $items
     */
    #[Pure]
    public static function aUnionNeedleWithoutStrictIsRejected(int|float $x, array $items): bool
    {
        return in_array($x, $items);
    }

    #[Ensures('$result === true')]
    public static function aUnionNeedleInALiteral(int|float $x): bool
    {
        if (!is_int($x) || $x < 1 || $x > 3) {
            return true;
        }

        return in_array($x, [1, 2, 3], true);
    }

    #[Ensures('$result !== $x * 2')]
    public static function aLiftedProductComparedStrictlyIsRejected(int|float $x): int|float
    {
        if (is_int($x) && $x >= 4611686018427387904) {
            return (float) $x * 2.0;
        }
        return 1;
    }

    #[Ensures('$result !== $x * 2')]
    public static function aPlainIntProductComparedStrictlyWithAUnionIsRejected(int $x): int|float
    {
        if ($x >= 4611686018427387904) {
            return (float) $x * 2.0;
        }
        return 1;
    }

    #[Ensures('$result === -$x')]
    public static function aNegatedUnionComparedStrictlyIsRejected(int|float $x): int|float
    {
        return is_int($x) && $x === PHP_INT_MIN ? 9.2233720368547758E18 : -$x;
    }

    #[Ensures('in_array($x * 2, [1.5, 2.5], true)')]
    public static function aLiftedProductSearchedStrictlyInFloatsIsRejected(int|float $x): bool
    {
        return true;
    }

    #[Requires('$a >= 0 && $a <= 100')]
    #[Ensures('$result == $a * 2')]
    public static function aLiftedProductComparedLooselyIsAccepted(int|float $a): int|float
    {
        return $a * 2;
    }

    #[Requires('!is_nan($x)')]
    #[Ensures('$result === $x')]
    public static function aPlainUnionComparedStrictlyIsAccepted(int|float $x): int|float
    {
        return $x;
    }

    #[Pure]
    public static function aModuloOfAUnionNeedsNarrowing(int|float $x): int
    {
        return $x % 2;
    }

    #[Pure]
    public static function aMinimumOfAUnionNeedsNarrowing(int|float $x): int
    {
        return min($x, 1);
    }

    #[Pure]
    #[Ensures('match ($x * 2) { 9.2233720368547758E18 => is_float($x), default => true }')]
    public static function aMatchOnALiftedProductIsRejected(int|float $x): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('match (-$x) { 9.2233720368547758E18 => is_float($x), default => true }')]
    public static function aMatchOnALiftedNegationIsRejected(int|float $x): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('match (abs($x)) { 9.2233720368547758E18 => is_float($x), default => true }')]
    public static function aMatchOnALiftedAbsoluteValueIsRejected(int|float $x): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('match ($u) { $n * 2 => is_int($u), default => true }')]
    public static function aMatchArmWithAPlainProductIsRejected(int $n, int|float $u): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('match ($x) { 1 => true, default => true }')]
    public static function aMatchOnAPlainUnionIsAccepted(int|float $x): bool
    {
        return true;
    }

    /**
     * @param list<string> $names
     */
    #[Pure]
    #[Ensures('in_array($x, $names, true)')]
    public static function aUnionNeedleWithNoMatchingMemberIsRejected(int|float $x, array $names): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('implies([$x * 2] === [$u] && is_int($x), is_int($u))')]
    public static function aListLiteralOfALiftedProductIsRejected(int|float $x, int|float $u): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('match ([$x * 2]) { [$u] => !is_int($x) || is_int($u), default => true }')]
    public static function aMatchOnAListLiteralOfALiftedProductIsRejected(int|float $x, int|float $u): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('implies([-$x] === [$u] && is_int($x), is_int($u))')]
    public static function aListLiteralOfALiftedNegationIsRejected(int|float $x, int|float $u): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('[$u] === [$v] || !is_nan($u) || !is_nan($v)')]
    public static function aListLiteralOfNumbersIsNotComparedStrictly(int|float $u, int|float $v): bool
    {
        return true;
    }

    #[Pure]
    #[Ensures('match ([$u]) { [$v] => true, default => !is_nan($u) || !is_nan($v) }')]
    public static function aMatchOnAListLiteralOfNumbersIsRejected(int|float $u, int|float $v): bool
    {
        return true;
    }

    #[Pure]
    public static function aModuloOfAStringUnionKeepsTheNarrowingHint(int|string $x): int
    {
        return $x % 2;
    }

    #[Pure]
    public static function aMinimumOfAStringUnionKeepsTheNarrowingHint(int|string $x): int
    {
        return min($x, 1);
    }
}

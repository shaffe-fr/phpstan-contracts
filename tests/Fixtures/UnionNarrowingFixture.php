<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * is_int(), is_float(), is_string(), is_bool() and a comparison with the literal false or true
 * tell which member of a union a value is, wherever a condition is read: if, early return, &&, ||,
 * the ternary, match (true), implies() and #[Requires].
 */
final class UnionNarrowingFixture
{
    #[Ensures('implies(is_int($rate), $result === (float) $rate)')]
    #[Ensures('implies(is_float($rate) && !is_nan($rate), $result === $rate)')]
    public static function normalizeRate(int|float $rate): float
    {
        if (is_int($rate)) {
            return (float) $rate;
        }

        return $rate;
    }

    #[Pure]
    public static function theFloatMemberHasNoOverflow(int|float $x): float
    {
        if (is_float($x)) {
            return $x * 2.0;
        }

        return 0.0;
    }

    #[Pure]
    public static function theIntMemberCanOverflow(int|float $x): int|float
    {
        if (is_int($x)) {
            return $x * 2;
        }

        return $x * 2.0;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 200')]
    public static function earlyReturnNarrowsToTheIntMember(int|float $x): int
    {
        if (!is_int($x)) {
            return 0;
        }

        return $x * 2;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function earlyReturnCanBeWrong(int|float $x): int
    {
        if (!is_int($x)) {
            return 0;
        }

        return $x * 2;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function ternaryNarrows(int|float $x): int
    {
        return is_int($x) ? $x + 1 : 0;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function conjunctionNarrowsItsRightOperand(int|float $x): int
    {
        if (is_int($x) && $x > 50) {
            return $x + 1;
        }

        return 0;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function disjunctionNarrowsItsRightOperand(int|float $x): int
    {
        if (!is_int($x) || $x > 50) {
            return 0;
        }

        return $x + 1;
    }

    #[Ensures('$result === 1 || $result === 2 || $result === 3')]
    public static function threeMembers(int|float|string $x): int
    {
        if (is_string($x)) {
            return 1;
        }
        if (is_int($x)) {
            return 2;
        }

        return 3;
    }

    #[Ensures('implies(is_string($x), $result === 1)')]
    #[Ensures('implies(is_int($x), $result === 2)')]
    #[Ensures('implies(is_float($x), $result === 3)')]
    public static function elseIfChain(int|float|string $x): int
    {
        if (is_string($x)) {
            return 1;
        } elseif (is_int($x)) {
            return 2;
        } else {
            return 3;
        }
    }

    /**
     * After the string is excluded the value is an int or a float, so is_float() alone tells them apart.
     */
    #[Ensures('implies(is_float($x) && !is_nan($x), $result === $x)')]
    public static function twoNarrowingsInARow(int|float|string $x): float
    {
        if (is_string($x)) {
            return 0.0;
        }
        if (is_float($x)) {
            return $x;
        }

        return (float) $x;
    }

    #[Pure]
    public static function aSmallerUnionIsLifted(int|float|string $x): float
    {
        if (is_string($x)) {
            return 0.0;
        }

        return $x + 1.0;
    }

    #[Pure]
    public static function matchTrueOverIntOrFloatIsExhaustive(int|float $x): string
    {
        return match (true) {
            is_int($x) => 'int',
            is_float($x) => 'float',
        };
    }

    #[Pure]
    public static function matchTrueNeedsEveryMember(int|float|string $x): string
    {
        return match (true) {
            is_int($x) => 'int',
            is_float($x) => 'float',
        };
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function matchTrueArmNarrows(int|float $x): int
    {
        return match (true) {
            is_int($x) => $x + 1,
            default => 0,
        };
    }

    /**
     * @param int<0, 100>|false $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function falseIsExcluded(int|false $x): int
    {
        if ($x === false) {
            return 0;
        }

        return $x + 1;
    }

    /**
     * @param int<0, 100>|false $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function notIdenticalToFalse(int|false $x): int
    {
        if ($x !== false) {
            return $x + 1;
        }

        return 0;
    }

    /**
     * @param int<0, 100>|false $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function falseOnTheLeft(int|false $x): int
    {
        return false === $x ? 0 : $x + 1;
    }

    #[Pure]
    public static function theIntMemberOfAnUnrangedUnionOverflows(int|false $x): int
    {
        return $x === false ? 0 : $x + 1;
    }

    #[Ensures('$result === false')]
    public static function theLiteralFalseIsFalse(int|false $x): bool
    {
        if ($x === false) {
            return $x;
        }

        return false;
    }

    #[Ensures('implies($result !== false, $result > 0)')]
    public static function aContractNarrowsWithTheLiteral(int $x): int|false
    {
        if ($x > 0) {
            return $x;
        }

        return false;
    }

    #[Ensures('implies($result !== false, $result >= 0)')]
    public static function aContractNarrowsWithTheLiteralAndFails(int $x): int|false
    {
        if ($x > -5) {
            return $x;
        }

        return false;
    }

    #[Ensures('is_float($result)')]
    public static function aContractCanAskTheType(int|float $x): int|float
    {
        return is_int($x) ? (float) $x : $x;
    }

    #[Ensures('is_float($result)')]
    public static function aContractCanAskTheTypeAndFails(int|float $x): int|float
    {
        return $x;
    }

    #[Ensures('is_int($result) || is_string($result)')]
    public static function aContractOnThreeMembers(int|float|string $x): int|string
    {
        return is_float($x) ? 0 : $x;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Requires('is_int($x)')]
    #[Ensures('$result >= 1 && $result <= 101')]
    public static function requiresNarrowsTheBody(int|float $x): int
    {
        return $x + 1;
    }

    #[Ensures('$result === 1.5')]
    public static function aNarrowedFloatMember(int|float $x): float
    {
        if (is_float($x)) {
            return 1.5;
        }

        return 1.5;
    }

    /**
     * @param int<0, 100>|bool $x
     */
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function isBoolKeepsTheBoolMember(int|bool $x): int
    {
        if (is_bool($x)) {
            return $x ? 1 : 0;
        }

        return $x;
    }

    #[Ensures('$result === 1 || $result === 2')]
    public static function aBoolMemberIsNotNarrowedByFalse(bool|string $x): int
    {
        if ($x === false) {
            return $x === false ? 1 : 2;
        }

        return is_bool($x) ? 1 : 2;
    }

    #[Ensures('implies(is_int($x), $result === 1)')]
    #[Ensures('implies(is_string($x), $result === 2)')]
    #[Ensures('implies($x === null, $result === 3)')]
    public static function aNullableUnion(int|string|null $x): int
    {
        if ($x === null) {
            return 3;
        }

        return is_int($x) ? 1 : 2;
    }

    #[Ensures('implies($x === null, $result === \'none\')')]
    #[Ensures('implies(is_string($x), $result === $x)')]
    #[Ensures('implies(is_int($x), $result === \'int\')')]
    public static function theNullStaysWhenTheTypeIsExcluded(int|string|null $x): string
    {
        if (is_int($x)) {
            return 'int';
        }

        return $x ?? 'none';
    }

    #[Ensures('$result === 1 || $result === 2')]
    public static function aNullableUnionLeftWithTwoMembers(int|string|float|null $x): int
    {
        if (is_float($x)) {
            return 1;
        }
        if ($x === null) {
            return 2;
        }

        return is_int($x) ? 1 : 2;
    }

    /**
     * @param int<0, 100>|null $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function aNullableIntIsNarrowedByIsInt(?int $x): int
    {
        if (is_int($x)) {
            return $x + 1;
        }

        return 0;
    }

    #[Ensures('$result === 1')]
    public static function aPlainTypeAnswersAtOnce(int $x): int
    {
        return is_int($x) && !is_string($x) && !is_float($x) && !is_bool($x) ? 1 : 2;
    }

    #[Ensures('$result === false')]
    public static function aTypeThatIsNotAMemberIsNeverTrue(int|float $x): bool
    {
        return is_string($x) || is_bool($x);
    }

    #[Ensures('$result === (is_int($x) || is_float($x))')]
    public static function aNullableIsTheTypeOnlyWhenNotNull(int|float|null $x): bool
    {
        return $x !== null;
    }

    #[Ensures('$result >= 0')]
    public static function aPropertyIsNarrowed(NarrowedHolder $holder): int
    {
        if (is_string($holder->value)) {
            return strlen($holder->value);
        }

        return 0;
    }

    #[Pure]
    public static function aWrongNarrowingIsAType(int|float $x): int
    {
        if (is_float($x)) {
            return $x;
        }

        return $x;
    }

    #[Pure]
    public static function notNarrowedAtAll(float|string $rate): float
    {
        return $rate * 2.0;
    }

    #[Pure]
    public static function aNullableUnionIsNotNarrowedByTheNullCheck(int|string|null $x): int
    {
        if ($x === null) {
            return 0;
        }

        return $x + 1;
    }

    #[Ensures('$result === 1')]
    public static function trueIsPinned(bool|string $x): int
    {
        if ($x === true) {
            return $x ? 1 : 2;
        }

        return 1;
    }

    #[Ensures('$result === 2')]
    public static function trueIsPinnedAndTheContractIsWrong(bool|string $x): int
    {
        if ($x === true) {
            return $x ? 1 : 2;
        }

        return 2;
    }

    #[Ensures('$result === 2')]
    public static function falseIsPinned(bool|string $x): int
    {
        if ($x === false) {
            return $x ? 1 : 2;
        }

        return 2;
    }

    #[Ensures('$result === 1')]
    public static function falseIsPinnedAndTheContractIsWrong(bool|string $x): int
    {
        if ($x === false) {
            return $x ? 1 : 2;
        }

        return 1;
    }

    #[Ensures('$result === 1 || $result === 3')]
    public static function notTrueKeepsTheFalseBool(bool|string $x): int
    {
        if ($x !== true) {
            if (is_bool($x)) {
                return $x ? 1 : 2;
            }

            return 3;
        }

        return 1;
    }

    #[Ensures('$result === 1 || $result === 2 || $result === 3')]
    public static function notTrueKeepsTheFalseBoolAndTheContractHolds(bool|string $x): int
    {
        if ($x !== true) {
            if (is_bool($x)) {
                return $x ? 1 : 2;
            }

            return 3;
        }

        return 1;
    }

    /**
     * @param int<0, 100>|true $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function aLiteralTrueMember(int|true $x): int
    {
        if ($x === true) {
            return 0;
        }

        return $x + 1;
    }

    /**
     * @param int<0, 100>|true $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function notIdenticalToTrue(int|true $x): int
    {
        if ($x !== true) {
            return $x + 1;
        }

        return 0;
    }

    /**
     * @param int<0, 100>|false $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function isBoolOnALiteralFalseMember(int|false $x): int
    {
        if (is_bool($x)) {
            return 0;
        }

        return $x + 1;
    }

    /**
     * @param int<0, 100>|false|null $x
     */
    #[Ensures('$result >= 0 && $result <= 101')]
    public static function notIdenticalToFalseLeavesTheNullableInt(int|false|null $x): int
    {
        if ($x !== false) {
            return $x === null ? 0 : $x + 1;
        }

        return 0;
    }

    #[Ensures('$result === 1')]
    public static function isStringCanBeEmpty(int|string $x): int
    {
        if (is_string($x)) {
            return $x === '' ? 0 : 1;
        }

        return 1;
    }

    #[Ensures('$result === 1')]
    public static function isBoolCanBeFalse(bool|string $x): int
    {
        if (is_bool($x)) {
            return $x ? 1 : 0;
        }

        return 1;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Requires('is_int($x)')]
    #[Ensures('$result <= 100')]
    public static function requiresIsIntAndTheContractIsWrong(int|float $x): int
    {
        return $x + 1;
    }

    /**
     * @param int|float|string $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result <= 100')]
    public static function anArmAfterAFailedArmNarrows(int|float|string $x): int
    {
        return match (true) {
            is_string($x) => 0,
            is_int($x) => $x + 1,
            default => 0,
        };
    }

    #[Pure]
    public static function aNarrowedVariableCannotBeReassigned(int|float $rate): float
    {
        if (is_int($rate)) {
            $rate = (float) $rate;
        }

        return 1.0;
    }

    #[Ensures('is_int($result + 1)')]
    public static function aTypeTestOfContractArithmeticIsRejected(int $x): int
    {
        return $x;
    }

    #[Ensures('!is_float($result * 2)')]
    public static function aTypeTestOfAProductIsRejected(int $x): int
    {
        return $x;
    }

    #[Ensures('is_int(abs($result))')]
    public static function aTypeTestOfAbsIsRejected(int $x): int
    {
        return $x;
    }

    #[Ensures('is_int(match (true) { default => $result + 1 })')]
    public static function aTypeTestOfArithmeticInAMatchArmIsRejected(int $x): int
    {
        return $x;
    }
    #[Ensures('!is_float(match (true) { $x > 0 => $result * 2, default => 0 })')]
    public static function aTypeTestOfArithmeticInAMatchConditionArmIsRejected(int $x): int
    {
        return $x;
    }
    #[Ensures('is_int([$result + 1][0])')]
    public static function aTypeTestOfArithmeticInAnArrayItemIsRejected(int $x): int
    {
        return $x;
    }
    #[Ensures('is_int(["a" => $result + 1]["a"])')]
    public static function aTypeTestOfArithmeticInAKeyedArrayItemIsRejected(int $x): int
    {
        return $x;
    }
    #[Requires('is_int(-$x)')]
    public static function aTypeTestOfANegationIsRejected(int $x): int
    {
        return $x;
    }

    #[Ensures('is_int($result) && (is_int($y) || is_float($y))')]
    public static function aTypeTestOfAVariableIsAccepted(int $x, int|float $y): int
    {
        return $x;
    }

    #[Pure]
    public static function theNameOfACallOperandIsKept(int|float $x): int
    {
        return intdiv($x, 2);
    }

    #[Pure]
    public static function theNameOfAPropertyOperandIsKept(NarrowedHolder $holder): float
    {
        return $holder->value * 2.0;
    }
}

final readonly class NarrowedHolder
{
    public function __construct(public float|string $value)
    {
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Unions of several types: the value is one member, which `===` and `match` tell apart.
 * An operation that some member does not take is rejected until the members are narrowed.
 */
final class UnionFixture
{
    #[Pure]
    public static function identityOfIntOrFloat(int|float $x): int|float
    {
        return $x;
    }

    #[Pure]
    public static function identityOfFloatOrString(float|string $x): float|string
    {
        return $x;
    }

    #[Pure]
    public static function identityOfIntOrFalse(int|false $x): int|false
    {
        return $x;
    }

    #[Pure]
    public static function identityOfBoolOrInt(bool|int $x): bool|int
    {
        return $x;
    }

    #[Requires('$x === $x')]
    #[Ensures('$result === $x')]
    public static function theMembersOrderDoesNotMatter(string|int|float $x): float|int|string
    {
        return $x;
    }

    #[Requires('$x === $x')]
    #[Ensures('$result === $x')]
    public static function identityIsProven(int|float $x): int|float
    {
        return $x;
    }

    #[Ensures('$result === 1')]
    public static function identityIsNotAlwaysOne(int|float $x): int|float
    {
        return $x;
    }

    #[Ensures('$result === $result')]
    public static function nanIsNotIdenticalToItself(float|string $x): float|string
    {
        return $x;
    }

    #[Ensures('$result === false || $result === $x')]
    public static function positiveOrFalse(int $x): int|false
    {
        if ($x > 0) {
            return $x;
        }

        return false;
    }

    #[Ensures('$result !== false')]
    public static function positiveOrFalseCanBeFalse(int $x): int|false
    {
        if ($x > 0) {
            return $x;
        }

        return false;
    }

    #[Ensures('$result === ($x === false)')]
    public static function equalToTheLiteralFalse(int|false $x): bool
    {
        return $x === false;
    }

    #[Requires('$x === false')]
    #[Ensures('$result === 0')]
    public static function falseIsTheLiteralMember(int|false $x): int
    {
        return $x === false ? 0 : 1;
    }

    #[Ensures('$result === 1')]
    public static function aBoolMemberIsNotTheLiteralFalse(bool|int $x): int
    {
        return $x === false ? 0 : 1;
    }

    #[Requires('$a === 1.5')]
    #[Ensures('$result === ($b === 1.5)')]
    public static function twoUnionsShareTheirMembers(int|float $a, float|string $b): bool
    {
        return $a === $b;
    }

    #[Requires('$a === false')]
    #[Ensures('$result === ($b === false)')]
    public static function aBoolMemberAgainstTheLiteralFalseOfAnotherUnion(bool|int $a, int|false $b): bool
    {
        return $a === $b;
    }

    #[Ensures('$result === false')]
    public static function anIntIsNeverAFloat(int|float $x): bool
    {
        return $x === 1 && $x === 1.0;
    }

    #[Requires('$x === 1.0')]
    #[Ensures('$result === false')]
    public static function oneFloatIsNotOneInt(int|float $x): bool
    {
        return $x === 1;
    }

    #[Ensures('$result === "one" || $result === "letter" || $result === "other"')]
    public static function matchOnAUnion(int|string $x): string
    {
        return match ($x) {
            1 => 'one',
            'a' => 'letter',
            default => 'other',
        };
    }

    #[Ensures('$result === "one"')]
    public static function matchOnAUnionCanTakeTheDefault(int|string $x): string
    {
        return match ($x) {
            1 => 'one',
            'a' => 'letter',
            default => 'other',
        };
    }

    #[Pure]
    public static function matchOnAUnionNeedsADefault(int|float $x): int
    {
        return match ($x) {
            1 => 10,
            2.5 => 20,
        };
    }

    #[Pure]
    public static function anIntBecomesTheUnion(int $x): int|float
    {
        return $x;
    }

    #[Pure]
    public static function aFloatBecomesTheUnion(float $x): int|float
    {
        return $x;
    }

    #[Pure]
    public static function aSmallerUnionBecomesTheWiderOne(int|false $x): int|float|false
    {
        return $x;
    }

    #[Pure]
    public static function aSmallerUnionBecomesTheNullableOne(int|false $x): int|false|null
    {
        return $x;
    }

    #[Pure]
    public static function aLiteralFalseBecomesTheUnion(): int|false
    {
        return false;
    }

    #[Pure]
    public static function aBoolBecomesBoolOrInt(bool $b): bool|int
    {
        return $b;
    }

    #[Pure]
    public static function aVariableHoldingFalseIsTheLiteral(): int|false
    {
        $failed = false;

        return $failed;
    }

    #[Pure]
    public static function aBoolThatMayBeTrueIsNotFalse(bool $b): int|false
    {
        return $b;
    }

    #[Pure]
    public static function anIntForAFloatOrStringReturn(int $x): float|string
    {
        return $x;
    }

    #[Pure]
    public static function aTernaryOfAMemberAndTheUnion(int|float $x, bool $b): int|float
    {
        return $b ? 1 : $x;
    }

    #[Requires('$x === $x')]
    #[Ensures('$result === null || $result === $x')]
    public static function aNullableUnion(int|float|null $x): int|float|null
    {
        return $x;
    }

    #[Requires('$x === $x')]
    #[Ensures('$result === 0 || $result === $x')]
    public static function aNullableUnionAfterTheNullCheck(int|float|null $x): int|float
    {
        if ($x === null) {
            return 0;
        }

        return $x;
    }

    #[Ensures('$result === ($x === null)')]
    public static function aNullableUnionAgainstNull(int|float|null $x): bool
    {
        return $x === null;
    }

    #[Ensures('$result === ($x === 5)')]
    public static function aNullableUnionAgainstAMember(int|float|null $x): bool
    {
        return $x === 5;
    }

    #[Pure]
    public static function aNullableUnionAgainstAnotherType(int|float|null $x): bool
    {
        return $x === 'a';
    }

    /**
     * @param int<0, 5>|string $x
     * @return int<0, 10>|string
     */
    #[Pure]
    public static function theRangeOfAMemberIsAssumed(int|string $x): int|string
    {
        return $x;
    }

    /**
     * @param int<0, 5>|string $x
     * @return int<0, 3>|string
     */
    #[Pure]
    public static function theRangeOfAMemberIsChecked(int|string $x): int|string
    {
        return $x;
    }

    /**
     * @param non-empty-string|int $x
     * @return non-empty-string|int
     */
    #[Pure]
    public static function aStringFactOfAMember(string|int $x): string|int
    {
        return $x;
    }

    /**
     * @return non-empty-string|int
     */
    #[Pure]
    public static function aStringFactOfAMemberViolated(string $x): string|int
    {
        return $x;
    }

    #[Pure]
    public static function branchesOfAnEnumAndAnIntAreNotAUnion(Suit $suit, bool $b): Suit|int
    {
        return $b ? $suit : 3;
    }

    #[Ensures('$result === ($x === Suit::Hearts)')]
    public static function anEnumMemberIsComparedByIdentity(Suit|int $x): bool
    {
        return $x === Suit::Hearts;
    }

    #[Pure]
    public static function aDataClassMember(UnionPoint|int $x): UnionPoint|int
    {
        return $x;
    }

    #[Pure]
    public static function aDataClassMemberIsComparedByIdentity(UnionPoint|int $a, UnionPoint|int $b): bool
    {
        return $a === $b;
    }

    #[Pure]
    public static function anIntAgainstADataClassUnion(UnionPoint|int $a): bool
    {
        return $a === 3;
    }

    /**
     * @param float|string $rate
     */
    #[Pure]
    public static function aPhpDocFloatOrStringNeedsTheNativeType(mixed $rate): int
    {
        return 1;
    }

    #[Pure]
    public static function additionOverflowsInTheIntMember(int|float $x): int|float
    {
        return $x + 1;
    }

    #[Pure]
    public static function negationOverflowsInTheIntMember(int|float $x): int|float
    {
        return -$x;
    }

    #[Pure]
    public static function comparisonOfAUnion(int|float $x): bool
    {
        return $x < 1;
    }

    #[Pure]
    public static function looseEqualityIsRejected(int|string $x): bool
    {
        return $x == 1;
    }

    #[Pure]
    public static function concatenationOfIntOrString(int|string $x): string
    {
        return $x . 'a';
    }

    #[Pure]
    public static function castToFloatIsRejected(int|string $x): float
    {
        return (float) $x;
    }

    #[Pure]
    public static function castToIntIsRejected(float|string $x): int
    {
        return (int) $x;
    }

    #[Pure]
    public static function aMemberIsNotTheUnion(int|float $x): int
    {
        return $x;
    }

    #[Pure]
    public static function aUnionIsNotAMemberTypeOfTheOtherBranch(int|float $x, bool $b): int|float
    {
        return $b ? $x : 'a';
    }

    #[Pure]
    public static function anArgumentOfAnotherTypeToAUnionParameter(): bool
    {
        return self::takesIntOrFloat('a');
    }

    #[Ensures('$result === true')]
    public static function anIntArgumentBecomesAFloatForAFloatOrString(): bool
    {
        return self::isFive(5);
    }

    #[Ensures('$result === false')]
    public static function anIntArgumentStaysAnIntForIntOrFloat(): bool
    {
        return self::isFiveAsFloat(5);
    }

    #[Ensures('$result === true')]
    public static function aStringArgumentStaysAString(): bool
    {
        return self::isAbc('abc');
    }

    #[Pure]
    public static function aListLiteralPassedAsAListOfUnions(): int
    {
        return self::countOfUnions([1]);
    }

    /** @param list<int|float> $items */
    #[Pure]
    public static function aListOfIntOrFloat(array $items): int
    {
        return 1;
    }

    /** @param array{rate: float|string} $row */
    #[Pure]
    public static function aShapeWithAUnionField(array $row): int
    {
        return 1;
    }

    #[Pure]
    public static function aMixedUnionOfClassAndList(UnionPoint|array $x): int
    {
        return 1;
    }

    /** @param int|list<int> $x */
    #[Pure]
    public static function aUnionWithAList(int|array $x): int
    {
        return 1;
    }

    #[Pure]
    public static function aUnionWithAnObject(int|object $x): int
    {
        return 1;
    }

    #[Pure]
    public static function aHolderOfAUnion(UnionHolder $holder): float|string
    {
        return $holder->value;
    }

    #[Ensures('$result === $s')]
    public static function aHolderBuiltFromAString(string $s): float|string
    {
        return (new UnionHolder($s))->value;
    }

    #[Pure]
    public static function aHolderOfAPhpDocUnion(UntypedUnionHolder $holder): int
    {
        return $holder->value === 1 ? 1 : 0;
    }

    private static function takesIntOrFloat(int|float $x): bool
    {
        return $x === 1;
    }

    private static function isFive(float|string $x): bool
    {
        return $x === 5.0;
    }

    private static function isFiveAsFloat(int|float $x): bool
    {
        return $x === 5.0;
    }

    private static function isAbc(float|string $x): bool
    {
        return $x === 'abc';
    }

    /** @param list<int|float> $items */
    private static function countOfUnions(array $items): int
    {
        return count($items);
    }
}

final readonly class UnionPoint
{
    public function __construct(public int $x)
    {
    }
}

final readonly class UnionHolder
{
    public function __construct(public float|string $value)
    {
    }
}

final readonly class UntypedUnionHolder
{
    /** @param float|string $value */
    public function __construct(public mixed $value)
    {
    }
}

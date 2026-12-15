<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

enum TableMode: string
{
    case Current = 'current';

    #[\Deprecated]
    case Legacy = 'legacy';
}

final class DeprecatedTableMembers
{
    #[\Deprecated]
    public const OLD = 10;

    public const CURRENT = 20;

    private const HIDDEN = ['a' => 1];
}

/**
 * A class constant that PHPStan folds to an array is read as the array literal it was written as: a lookup table.
 * Every check that applies to a scalar constant applies to it, one test each.
 */
final class ConstantTables
{
    public const array FACTORS = ['kg' => 1000.0, 'g' => 1.0, 'lb' => 453.592];

    public const array DAYS = [1 => 31, 2 => 28, 3 => 31];

    public const array CODES = [10, 20, 30];

    public const array LABELS = [TableMode::Current->value => 'now'];

    public const array MODES = ['current' => TableMode::Current];

    public const array EMPTY = [];

    public const array MIXED_KEYS = ['a' => 1, 5 => 2];

    public const array NESTED = ['a' => [1]];

    public const array NULLABLE = ['a' => 1, 'b' => null];

    public const array FLAGS = ['on' => true, 'off' => false];

    public const array OF_DEPRECATED = ['a' => DeprecatedTableMembers::OLD];

    public const array OF_CURRENT = ['a' => DeprecatedTableMembers::CURRENT];

    public const array OF_DEPRECATED_CASE = ['a' => TableMode::Legacy];

    public const array PRINTED_VALUE = ['a' => 'v' . 0.5];

    public const array FLOAT_KEY = [1.5 => 'a'];

    public const array WHOLE_FLOAT_KEY = [2.0 => 'a'];

    public const array OF_GLOBAL = ['a' => PRINTED];

    public const array OF_SEVEN = ['a' => SEVEN];

    public const array OF_RUNTIME = ['a' => DEFINED_AT_RUNTIME];

    public const array OF_HIDDEN = ['a' => 1];

    /**
     * @param 'kg'|'g'|'lb' $unit
     */
    #[Ensures('$result > 0.0')]
    public static function factorOfAKnownUnit(string $unit): float
    {
        return self::FACTORS[$unit];
    }

    /**
     * @param 'kg'|'g'|'oz' $unit
     */
    #[Ensures('$result > 0.0')]
    public static function factorOfAnUnknownUnit(string $unit): float
    {
        return self::FACTORS[$unit];
    }

    #[Ensures('$result > 0.0')]
    public static function factorOfAnyString(string $unit): float
    {
        return self::FACTORS[$unit];
    }

    #[Ensures('$result === 1000.0')]
    public static function factorOfALiteralKey(): float
    {
        return self::FACTORS['kg'];
    }

    #[Ensures('$result === 1000.0')]
    public static function factorOfAMissingLiteralKey(): float
    {
        return self::FACTORS['oz'];
    }

    #[Ensures('$result >= 1.0')]
    public static function factorWithADefault(string $unit): float
    {
        return self::FACTORS[$unit] ?? 1.0;
    }

    #[Ensures('$result >= 2.0')]
    public static function factorWithADefaultBroken(string $unit): float
    {
        return self::FACTORS[$unit] ?? 1.0;
    }

    #[Ensures('$result > 0.0')]
    public static function factorAfterIsset(string $unit): float
    {
        if (isset(self::FACTORS[$unit])) {
            return self::FACTORS[$unit];
        }

        return 1.0;
    }

    #[Ensures('$result > 0.0')]
    public static function factorAfterArrayKeyExists(string $unit): float
    {
        if (array_key_exists($unit, self::FACTORS)) {
            return self::FACTORS[$unit];
        }

        return 1.0;
    }

    #[Ensures('$result === 3')]
    public static function countsTheTable(): int
    {
        return count(self::FACTORS);
    }

    #[Ensures('$result === 3')]
    public static function countsTheTableBroken(): int
    {
        return count(self::FACTORS) + 1;
    }

    #[Ensures('$result === true')]
    public static function knowsTheUnits(): bool
    {
        return array_key_exists('kg', self::FACTORS) && !array_key_exists('oz', self::FACTORS);
    }

    #[Ensures('$result === ($value === 10 || $value === 20 || $value === 30)')]
    public static function searchesTheValues(int $value): bool
    {
        return in_array($value, self::CODES, true);
    }

    /**
     * @return array<string, float>
     */
    #[Ensures('count($result) === 3 && $result[\'kg\'] === 1000.0')]
    public static function returnsTheTableAsAMap(): array
    {
        return self::FACTORS;
    }

    /**
     * @param int<1, 3> $month
     */
    #[Ensures('$result >= 28 && $result <= 31')]
    public static function daysOfAMonth(int $month): int
    {
        return self::DAYS[$month];
    }

    /**
     * @param int<1, 4> $month
     */
    #[Ensures('$result >= 28 && $result <= 31')]
    public static function daysOfAMonthOutsideTheTable(int $month): int
    {
        return self::DAYS[$month];
    }

    /**
     * @param int<0, 2> $index
     */
    #[Ensures('$result >= 10 && $result <= 30')]
    public static function codeAt(int $index): int
    {
        return self::CODES[$index];
    }

    /**
     * @param int<0, 3> $index
     */
    #[Ensures('$result >= 10 && $result <= 30')]
    public static function codeAtOutsideTheList(int $index): int
    {
        return self::CODES[$index];
    }

    #[Ensures('$result === 0')]
    public static function countsTheEmptyTable(): int
    {
        return count(self::EMPTY);
    }

    #[Ensures('$result === 1')]
    public static function readsANullableValue(): int
    {
        return self::NULLABLE['a'] ?? 0;
    }

    #[Ensures('$result === 0')]
    public static function readsANullValue(): int
    {
        return self::NULLABLE['b'] ?? 0;
    }

    /**
     * @param 'on'|'off' $key
     */
    #[Ensures('$result === ($key === \'on\')')]
    public static function readsABoolTable(string $key): bool
    {
        return self::FLAGS[$key];
    }

    #[Ensures('$result === TableMode::Current')]
    public static function readsAnEnumCase(): TableMode
    {
        return self::MODES['current'];
    }

    #[Ensures('$result === 20')]
    public static function readsAValueOfACurrentConstant(): int
    {
        return self::OF_CURRENT['a'];
    }

    #[Requires('$key === "current"')]
    #[Ensures('$result === "now"')]
    public static function readsAKeyBuiltFromAnEnumValue(string $key): string
    {
        return self::LABELS[$key];
    }

    #[Pure]
    public static function readsAnArrayWithMixedKeys(): int
    {
        return self::MIXED_KEYS['a'];
    }

    #[Pure]
    public static function readsANestedArray(): int
    {
        $nested = self::NESTED;

        return 1;
    }

    #[Pure]
    public static function readsADeprecatedValue(): int
    {
        return self::OF_DEPRECATED['a'];
    }

    #[Pure]
    public static function readsADeprecatedCaseValue(): TableMode
    {
        return self::OF_DEPRECATED_CASE['a'];
    }

    #[Ensures('$result === "v0.5"')]
    public static function readsAValueThatPrintsAFloat(): string
    {
        return self::PRINTED_VALUE['a'];
    }

    #[Pure]
    public static function readsAFloatKey(): string
    {
        return self::FLOAT_KEY[1];
    }

    #[Pure]
    public static function readsAWholeFloatKey(): string
    {
        return self::WHOLE_FLOAT_KEY[2];
    }

    #[Ensures('$result === "v0.3"')]
    public static function readsAGlobalConstantThatPrintsAFloat(): string
    {
        return self::OF_GLOBAL['a'];
    }

    #[Ensures('$result === 7')]
    public static function readsAGlobalConstant(): int
    {
        return self::OF_SEVEN['a'];
    }

    #[Ensures('$result === 3')]
    public static function readsAConstantOnlyKnownAtRuntime(): int
    {
        return self::OF_RUNTIME['a'];
    }

    #[Ensures('$result === 1')]
    public static function readsAnotherClassPrivateTable(): int
    {
        return DeprecatedTableMembers::HIDDEN['a'];
    }

    #[Ensures('$result === 1')]
    public static function readsAnOwnTable(): int
    {
        return self::OF_HIDDEN['a'];
    }
}

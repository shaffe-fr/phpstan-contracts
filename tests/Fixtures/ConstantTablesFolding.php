<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures;
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * Initializers whose folded array is not the array PHP builds.
 */
final class ConstantTablesFolding
{
    public const array NEGATIVE_THEN_AUTO = [-5 => 'a', 'b'];
    public const array NEGATIVE_BY_NAME = ['x' => self::NEGATIVE_THEN_AUTO];
    public const array PLUS = [-5 => 'a'] + [0 => 'x', 1 => 'y'];
    public const array OVERFLOW = [...[PHP_INT_MAX => 'a'], ...['b']];
    public const array NULL_KEY = [null => 'a'];
    public const array SPREAD = [...[3 => 'a', 1 => 'b'], 'c'];
    public const array DUPLICATE = [1 => 'a', 1 => 'b'];
    public const array NUMERIC_KEYS = ['1' => 'a', '01' => 'b', true => 'c'];
    public const array NEGATIVE_THEN_SPREAD = [-5 => 'a', ...['b']];
    public const array LIST = ['b'];
    public const array NEGATIVE_THEN_SPREAD_CONSTANT = [-5 => 'a', ...self::LIST];
    public const array NEGATIVE_THEN_NESTED_SPREAD = [-5 => 'a', ...[...['b']]];
    public const array STRING_SPREAD = ['k' => 1, ...['m' => 2]];
    public const string PICK = [-5 => 'a', 'b'][0];
    public const array OF_NEGATIVE = [...self::NEGATIVE_THEN_AUTO];
    public const string OS = PHP_OS;
    public const string OF_ENUM = ConstantTablesFoldingEnum::A->value;
    public const array MAX_THEN_SPREAD = [PHP_INT_MAX => 'a', ...['b']];
    public const array ALL_KEYED = [-5 => 'a', 0 => 'b'];

    #[Ensures('$result === "b"')]
    public static function negativeThenAutomatic(): string
    {
        return self::NEGATIVE_THEN_AUTO[0];
    }

    #[Ensures('$result === 2')]
    public static function negativeThenAutomaticCount(): int
    {
        return count(self::OF_NEGATIVE);
    }

    #[Ensures('$result === "b"')]
    public static function negativeThenSpread(): string
    {
        return self::NEGATIVE_THEN_SPREAD[0];
    }

    #[Ensures('$result === "b"')]
    public static function negativeThenSpreadConstant(): string
    {
        return self::NEGATIVE_THEN_SPREAD_CONSTANT[0];
    }

    #[Ensures('$result === 2')]
    public static function negativeThenNestedSpread(): int
    {
        return count(self::NEGATIVE_THEN_NESTED_SPREAD);
    }

    #[Ensures('$result === 2')]
    public static function stringSpread(): int
    {
        return self::STRING_SPREAD['m'];
    }

    #[Ensures('$result === "b"')]
    public static function misfoldedPick(): string
    {
        return self::PICK;
    }

    #[Pure]
    public static function plusOnTables(): bool
    {
        return isset(self::PLUS[0]);
    }

    #[Ensures('$result === 3')]
    public static function overflowingKey(): int
    {
        return count(self::OVERFLOW);
    }

    #[Ensures('$result === "a"')]
    public static function nullKey(): string
    {
        return self::NULL_KEY[''];
    }

    #[Ensures('$result === "b"')]
    public static function allKeyed(): string
    {
        return self::ALL_KEYED[0];
    }

    #[Ensures('$result === true')]
    public static function searchesAnOverflowingTable(): bool
    {
        return in_array('a', self::OVERFLOW, true);
    }

    #[Ensures('$result === "x"')]
    public static function notATable(): string
    {
        return self::OS;
    }

    /**
     * @return array<string, float>
     */
    #[Ensures('$result[\'oz\'] === 28.0 && $result[\'kg\'] === 1000.0')]
    public static function writesToACopyOfATable(): array
    {
        $table = ConstantTables::FACTORS;
        $table['oz'] = 28.0;
        return $table;
    }
    #[Ensures('$result === "b"')]
    public static function enumValue(): string
    {
        return ConstantTablesFoldingEnum::A->value;
    }
    #[Ensures('$result === "b"')]
    public static function enumValueOfConstant(): string
    {
        return self::OF_ENUM;
    }
    #[Ensures('$result === "a"')]
    public static function maxThenSpread(): string
    {
        return self::MAX_THEN_SPREAD[PHP_INT_MAX];
    }
}
enum ConstantTablesFoldingEnum: string
{
    case A = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
    case B = 'x';
}

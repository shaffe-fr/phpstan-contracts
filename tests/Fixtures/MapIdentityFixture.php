<?php
declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * `===` on arrays with keys: the same keys in the same order, with an identical value under each. Each way to
 * leave the subset has a reason.
 */
final class MapIdentityFixture
{
    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('$result === $rates')]
    public static function returnsTheInput(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('$result !== $rates')]
    public static function returnsTheInputClaimedDifferent(array $rates): array
    {
        return $rates;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Requires('$first !== $second')]
    #[Ensures('$result === false')]
    public static function theOrderOfTheKeysCounts(string $first, string $second): bool
    {
        $a = [];
        $a[$first] = 1;
        $a[$second] = 2;
        $b = [];
        $b[$second] = 2;
        $b[$first] = 1;

        return $a === $b;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Requires('$first !== $second')]
    #[Ensures('$result === true')]
    public static function theSameWritesInTheSameOrder(string $first, string $second): bool
    {
        $a = [];
        $a[$first] = 1;
        $a[$second] = 2;
        $b = [];
        $b[$first] = 1;
        $b[$second] = 2;

        return $a === $b;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Requires('$first !== $second')]
    #[Ensures('$result === true')]
    public static function overwritingKeepsThePosition(string $first, string $second): bool
    {
        $a = [];
        $a[$first] = 1;
        $a[$second] = 2;
        $a[$first] = 3;
        $b = [];
        $b[$first] = 3;
        $b[$second] = 2;

        return $a === $b;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Requires('$first !== $second')]
    #[Ensures('$result === false')]
    public static function overwritingKeepsThePositionButNotTheValue(string $first, string $second): bool
    {
        $a = [];
        $a[$first] = 1;
        $a[$second] = 2;
        $a[$first] = 3;
        $b = [];
        $b[$first] = 1;
        $b[$second] = 2;

        return $a === $b;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Requires('count($rates) === 2')]
    #[Ensures('$result === false')]
    public static function aMapOfTwoKeysIsNotAMapOfOne(array $rates): bool
    {
        return $rates === ['kg' => 1000];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function aMapIsNotTheLiteralOfOneKey(array $rates): bool
    {
        return $rates === ['kg' => 100];
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Requires('$first === "kg" && $second === "g"')]
    #[Ensures('$result === false')]
    public static function theOrderOfTheLiteralCounts(string $first, string $second): bool
    {
        $a = [];
        $a[$first] = 100;
        $a[$second] = 1;

        return $a === ['g' => 1, 'kg' => 100];
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Requires('$first === "kg" && $second === "g"')]
    #[Ensures('$result === true')]
    public static function aMapBuiltInTheOrderOfTheLiteral(string $first, string $second): bool
    {
        $a = [];
        $a[$first] = 100;
        $a[$second] = 1;

        return $a === ['kg' => 100, 'g' => 1];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === (count($rates) === 0)')]
    public static function comparesToTheEmptyArray(array $rates): bool
    {
        return $rates === [];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === (count($rates) !== 0)')]
    public static function comparesToTheEmptyArrayWithNotIdentical(array $rates): bool
    {
        return $rates !== [];
    }

    #[Requires('$first === 0 && $second === 2')]
    #[Ensures('$result === true')]
    public static function anIntKeyedLiteral(int $first, int $second): bool
    {
        $names = [];
        $names[$first] = 5;
        $names[$second] = 7;

        return $names === [0 => 5, 2 => 7];
    }

    #[Requires('$first === 0 && $second === 2')]
    #[Ensures('$result === false')]
    public static function anIntKeyedLiteralInAnotherOrder(int $first, int $second): bool
    {
        $names = [];
        $names[$first] = 5;
        $names[$second] = 7;

        return $names === [2 => 7, 0 => 5];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Ensures('$result === false')]
    public static function twoInputMapsClaimedDifferent(array $rates, array $other): bool
    {
        return $rates === $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesTwoMapsWithNotIdentical(array $rates, array $other): bool
    {
        return $rates !== $other;
    }

    /**
     * @param array<string, bool> $flags
     * @param array<string, bool> $other
     */
    #[Pure]
    public static function comparesMapsOfBools(array $flags, array $other): bool
    {
        return $flags === $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<int, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesMapsWithDifferentKeys(array $rates, array $other): bool
    {
        return $rates === $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 1000>> $other
     */
    #[Pure]
    public static function comparesMapsWithDifferentValueTypes(array $rates, array $other): bool
    {
        return $rates === $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param list<int<0, 100>> $list
     */
    #[Pure]
    public static function comparesAMapWithAList(array $rates, array $list): bool
    {
        return $rates === $list;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array{net: int<0, 100>} $shape
     */
    #[Pure]
    public static function comparesAMapWithAnOpenShape(array $rates, array $shape): bool
    {
        return $rates === $shape;
    }

    /**
     * @param array<int, int<0, 100>> $rates
     */
    #[Pure]
    public static function comparesAnIntKeyedMapWithAStringKeyedLiteral(array $rates): bool
    {
        return $rates === ['kg' => 1];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function comparesAMapWithALiteralOfAnotherType(array $rates): bool
    {
        return $rates === ['kg' => 'one'];
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesANullableMap(?array $rates, array $other): bool
    {
        return $rates === $other;
    }

    /**
     * @param non-decimal-int-string $key
     */
    #[Pure]
    public static function comparesMapsOfFloats(string $key, float $x): bool
    {
        $a = [];
        $a[$key] = $x;
        $b = [];
        $b[$key] = $x;

        return $a === $b;
    }

    /**
     * @param non-decimal-int-string $key
     */
    #[Pure]
    public static function comparesAMapOfFloatsWithALiteral(string $key, float $x): bool
    {
        $a = [];
        $a[$key] = $x;

        return $a === ['kg' => 1.5];
    }

    /**
     * @param array<string, RateRow> $rows
     * @param array<string, RateRow> $other
     */
    #[Pure]
    public static function comparesMapsOfDataClasses(array $rows, array $other): bool
    {
        return $rows === $other;
    }

    /**
     * @param array<string, array{net: int<0, 100>}> $lines
     * @param array<string, array{net: int<0, 100>}> $other
     */
    #[Pure]
    public static function comparesMapsOfShapes(array $lines, array $other): bool
    {
        return $lines === $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesMapsLoosely(array $rates, array $other): bool
    {
        return $rates == $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesMapsWithNotEqual(array $rates, array $other): bool
    {
        return $rates != $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function ordersMaps(array $rates, array $other): bool
    {
        return $rates < $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function ordersAMapWithALiteral(array $rates): bool
    {
        return $rates >= ['kg' => 1];
    }
}

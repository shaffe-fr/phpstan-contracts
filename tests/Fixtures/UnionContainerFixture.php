<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Unions inside lists, array shapes and arrays with keys, and the container that is widened to one of them:
 * `array<string, float>` returned as `array<string, float|string>`.
 */
final class UnionContainerFixture
{
    /**
     * @return array<string, float>
     */
    #[Pure]
    public static function conversions(float $kilograms): array
    {
        return ['kg' => $kilograms, 'g' => $kilograms * 1000.0];
    }

    /**
     * @return array<string, float|string>
     */
    #[Requires('$kilograms === $kilograms')]
    #[Ensures('count($result) === 2 && $result["kg"] === $kilograms')]
    public static function widensAMapOfFloats(float $kilograms): array
    {
        return self::conversions($kilograms);
    }

    /**
     * @return array<string, float|string>
     */
    #[Ensures('count($result) === 3')]
    public static function widensAMapOfFloatsClaimedToHaveThreeKeys(float $kilograms): array
    {
        return self::conversions($kilograms);
    }

    /**
     * @return array<string, float|string>
     */
    #[Ensures('$result["kg"] === 0.0')]
    public static function widensAMapOfFloatsClaimedToBeZero(float $kilograms): array
    {
        return self::conversions($kilograms);
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int|string>
     */
    #[Ensures('count($result) === count($counts)')]
    public static function widensAMapInput(array $counts): array
    {
        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int|string>
     */
    #[Requires('array_key_exists($key, $counts)')]
    #[Ensures('$result[$key] === $counts[$key] && is_int($result[$key])')]
    public static function widensAMapInputAndKeepsItsValues(array $counts, string $key): array
    {
        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int|string>
     */
    #[Requires('array_key_exists($key, $counts)')]
    #[Ensures('is_string($result[$key])')]
    public static function widensAMapInputAndClaimsAString(array $counts, string $key): array
    {
        return $counts;
    }

    /**
     * @param array<int, int> $byId
     * @return array<int, int|string>
     */
    #[Ensures('count($result) === count($byId)')]
    public static function widensAnIntKeyedMap(array $byId): array
    {
        return $byId;
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int|string>
     */
    #[Pure]
    public static function widensAMapOnlyWhereItIsBuilt(array $counts, string $key): array
    {
        $result = $counts;
        $result[$key] = 'x';

        return $result;
    }

    /**
     * @param list<int> $numbers
     * @return list<int|float>
     */
    #[Ensures('count($result) === count($numbers)')]
    public static function widensAListToIntOrFloat(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<int> $numbers
     * @return list<int|string>
     */
    #[Requires('count($numbers) > 0')]
    #[Ensures('is_int($result[0]) && $result[0] === $numbers[0]')]
    public static function widensAListAndKeepsItsValues(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<int> $numbers
     * @return list<int|string>
     */
    #[Requires('count($numbers) > 0')]
    #[Ensures('is_string($result[0])')]
    public static function widensAListAndClaimsAString(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<int> $numbers
     * @return list<?int>
     */
    #[Ensures('count($result) === count($numbers)')]
    public static function widensAListToNullableElements(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<int> $numbers
     * @return list<?int>
     */
    #[Requires('count($numbers) > 0')]
    #[Ensures('$result[0] === null')]
    public static function widensAListToNullableElementsAndClaimsNull(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<int> $numbers
     * @return ?list<int|string>
     */
    #[Ensures('$result !== null && count($result) === count($numbers)')]
    public static function widensAListToANullableList(array $numbers): ?array
    {
        return $numbers;
    }

    /**
     * @param list<int|string> $items
     * @return list<int|string|null>
     */
    #[Ensures('count($result) === count($items)')]
    public static function widensUnionElementsToNullableUnionElements(array $items): array
    {
        return $items;
    }

    /**
     * @param list<?int> $numbers
     * @return list<int|string|null>
     */
    #[Requires('count($numbers) > 0')]
    #[Ensures('($result[0] === null) === ($numbers[0] === null)')]
    public static function widensNullableElementsToNullableUnionElements(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<?int> $numbers
     * @return list<int|string|null>
     */
    #[Requires('count($numbers) > 0')]
    #[Ensures('$result[0] === null')]
    public static function widensNullableElementsAndClaimsNull(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param ?list<int> $numbers
     * @return ?list<int|string>
     */
    #[Ensures('($numbers === null) === ($result === null)')]
    public static function widensANullableList(?array $numbers): ?array
    {
        return $numbers;
    }

    /**
     * @param list<int|string> $items
     */
    #[Requires('count($items) > 0')]
    #[Ensures('$result === is_int($items[0])')]
    public static function readsAnElementOfAUnionList(array $items): bool
    {
        return is_int($items[0]);
    }

    /**
     * @param list<int|string> $items
     */
    #[Requires('count($items) > 0')]
    public static function narrowsAnElementOfAUnionList(array $items): int
    {
        $first = $items[0];

        return is_int($first) ? $first : 0;
    }

    /**
     * @param list<int|string> $items
     */
    #[Ensures('$result >= 0')]
    public static function countsAUnionList(array $items): int
    {
        return count($items);
    }

    /**
     * @param list<int|string> $items
     * @return list<int|string>
     */
    #[Ensures('$result === $items')]
    public static function returnsAUnionListUnchanged(array $items): array
    {
        return $items;
    }

    /**
     * @param array<string, int|string> $row
     */
    #[Requires('array_key_exists("id", $row)')]
    #[Ensures('is_int($result) || is_string($result)')]
    public static function readsAUnionMapValue(array $row): int|string
    {
        return $row['id'];
    }

    /**
     * @param array<string, int|string> $row
     */
    #[Pure]
    public static function readsAUnionMapValueWithoutAGuard(array $row): int|string
    {
        return $row['id'];
    }

    /**
     * @param array<string, int|string> $row
     */
    #[Requires('isset($row["id"]) && is_int($row["id"])')]
    #[Ensures('$result === $row["id"]')]
    public static function narrowsAUnionMapValueInAContract(array $row): int
    {
        $id = $row['id'];

        return is_int($id) ? $id : 0;
    }

    /**
     * @param array<string, int|string> $row
     */
    #[Ensures('$result === (isset($row["id"]) ? $row["id"] : "none")')]
    public static function coalescesAUnionMapValue(array $row): int|string
    {
        return $row['id'] ?? 'none';
    }

    /**
     * @param array<string, int|string> $row
     * @return array<string, int|string>
     */
    #[Requires('array_key_exists("id", $row)')]
    #[Ensures('$result["id"] === $row["id"]')]
    public static function returnsAUnionMapUnchanged(array $row): array
    {
        return $row;
    }

    /**
     * @param array{rate: int|float, label: string} $line
     */
    #[Requires('$line["rate"] === $line["rate"]')]
    #[Ensures('$result === $line["rate"]')]
    public static function readsAUnionShapeField(array $line): int|float
    {
        return $line['rate'];
    }

    /**
     * @param array{rate: int|float, label: string} $line
     */
    #[Ensures('is_int($result)')]
    public static function claimsTheUnionShapeFieldIsAnInt(array $line): int|float
    {
        return $line['rate'];
    }

    /**
     * @param array{rate: float|string, label: string} $line
     */
    #[Pure]
    public static function anInputShapeFieldThatTakesAnIntAsAFloat(array $line): string
    {
        return $line['label'];
    }

    /**
     * @param array<string, float|string> $row
     */
    #[Pure]
    public static function anInputMapValueThatTakesAnIntAsAFloat(array $row): int
    {
        return count($row);
    }

    /**
     * @param list<float|string> $items
     */
    #[Pure]
    public static function anInputListElementThatTakesAnIntAsAFloat(array $items): int
    {
        return count($items);
    }

    /**
     * @return list<int|float>
     */
    #[Pure]
    public static function aLiteralOfDifferentTypesIsStillNotAList(): array
    {
        return [1, 2.5];
    }

    /**
     * @return array<int, int>
     */
    #[Pure]
    public static function aListWhereAnIntKeyedArrayIsDeclared(): array
    {
        return [1, 2];
    }

    /**
     * @param list<int> $numbers
     * @return array<int, int>
     */
    #[Pure]
    public static function aListParameterWhereAnIntKeyedArrayIsReturned(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param array<string, int> $counts
     * @return list<int>
     */
    #[Pure]
    public static function aMapWhereAListIsReturned(array $counts): array
    {
        return $counts;
    }

    /**
     * @param array<string, int|string> $row
     * @return array<string, int>
     */
    #[Pure]
    public static function aMapIsNotNarrowedByAReturn(array $row): array
    {
        return $row;
    }

    /**
     * @param array<int, int> $byId
     */
    #[Ensures('$result === count($byId)')]
    public static function passesAMapToACallee(array $byId): int
    {
        return self::sizeOf($byId);
    }

    /**
     * @param array<int, int> $byId
     */
    private static function sizeOf(array $byId): int
    {
        return count($byId);
    }

    /**
     * @param list<int> $numbers
     */
    #[Pure]
    public static function passesAListWhereAnIntKeyedArrayIsDeclared(array $numbers): int
    {
        return self::sizeOf($numbers);
    }

    /**
     * @param array<string, int> $counts
     */
    #[Ensures('$result === count($counts)')]
    public static function passesAMapToAUnionCallee(array $counts): int
    {
        return self::sizeOfUnions($counts);
    }

    /**
     * @param array<string, int|string> $row
     */
    private static function sizeOfUnions(array $row): int
    {
        return count($row);
    }

    #[Ensures('$result === 2')]
    public static function passesAClosedShapeToACallee(): int
    {
        return self::sizeOfUnions(['a' => 1, 'b' => 'x']);
    }

    /**
     * @return array<string, int|string>
     */
    #[Ensures('count($result) === 1 && $result["a"] === 1')]
    public static function returnsTheMapOfACallee(): array
    {
        return self::singleton();
    }

    /**
     * @return array<string, int>
     */
    private static function singleton(): array
    {
        return ['a' => 1];
    }

    /**
     * @return array<string, int|string>
     */
    #[Ensures('$result === $holder->rates')]
    public static function widensAMapPropertyAndComparesIt(MapHolder $holder): array
    {
        return $holder->rates;
    }

    /**
     * @return array<string, int|string>
     */
    #[Ensures('count($result) === count($holder->rates)')]
    public static function widensAMapProperty(MapHolder $holder): array
    {
        return $holder->rates;
    }

    /**
     * @param list<int<0, 10>|float> $xs
     */
    #[Requires('count($xs) > 0')]
    #[Ensures('$result === true')]
    public static function aRangedIntNextToAFloatInAListInput(array $xs): bool
    {
        $x = $xs[0];

        return is_float($x) || $x <= 10;
    }

    /**
     * @param list<float|0> $xs
     */
    #[Requires('count($xs) > 0')]
    #[Ensures('$result === true')]
    public static function aLiteralIntNextToAFloatInAListInput(array $xs): bool
    {
        return is_float($xs[0]) || $xs[0] === 0;
    }

    /**
     * @param array{rate: int<0, 10>|float} $line
     */
    #[Ensures('$result === true')]
    public static function aRangedIntNextToAFloatInAShapeInput(array $line): bool
    {
        return is_float($line['rate']) || $line['rate'] <= 10;
    }

    /**
     * @param array<string, int<0, 10>|float> $row
     */
    #[Requires('isset($row["a"])')]
    #[Ensures('$result === true')]
    public static function aRangedIntNextToAFloatInAMapInput(array $row): bool
    {
        return is_float($row['a']) || $row['a'] <= 10;
    }

    /**
     * @param int<0, 10>|float $x
     */
    #[Ensures('$result === true')]
    public static function aRangedIntNextToAFloatInAScalarInput(int|float $x): bool
    {
        return is_float($x) || $x <= 10;
    }

    /**
     * @param int|float $x
     */
    #[Requires('!is_int($x) || ($x >= 0 && $x <= 10)')]
    #[Ensures('$result === true')]
    public static function theRangeOfAnIntOrFloatStatedWithARequires(int|float $x): bool
    {
        return is_float($x) || $x <= 10;
    }

    /**
     * @param ?list<int> $numbers
     */
    #[Ensures('($numbers === null) === ($result === 0)')]
    public static function passesANullableListToAWiderParameter(?array $numbers): int
    {
        return self::countOrZero($numbers);
    }

    /**
     * @param ?list<int|string> $items
     */
    private static function countOrZero(?array $items): int
    {
        return $items === null ? 0 : 1;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Arrays with string or int keys, as inputs and results, and what a verified method can do with them
 * without loops: read a key, test it, count, search the values. Each way to leave the subset has a reason.
 */
final class MapFixture
{
    private const DEFAULT_RATE = 500;

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0 && $result <= 100000')]
    public static function rateFor(array $rates, string $country): int
    {
        return $rates[$country] ?? self::DEFAULT_RATE;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function rateForBroken(array $rates, string $country): int
    {
        return $rates[$country];
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsAfterArrayKeyExists(array $rates, string $country): int
    {
        if (array_key_exists($country, $rates)) {
            return $rates[$country];
        }

        return 0;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsAfterIsset(array $rates, string $country): int
    {
        if (isset($rates[$country])) {
            return $rates[$country];
        }

        return 0;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsAfterAnEarlyReturn(array $rates, string $country): int
    {
        if (!array_key_exists($country, $rates)) {
            return 0;
        }

        return $rates[$country];
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsWithAWrongGuard(array $rates, string $country): int
    {
        if (count($rates) > 0) {
            return $rates[$country];
        }

        return 0;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsAGuardForAnotherKey(array $rates, string $country, string $other): int
    {
        if (array_key_exists($other, $rates)) {
            return $rates[$country];
        }

        return 0;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsALiteralKeyWithoutAGuard(array $rates): int
    {
        return $rates['FR'];
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsALiteralKeyWithAGuard(array $rates): int
    {
        return isset($rates['FR']) ? $rates['FR'] : 0;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Requires('array_key_exists($country, $rates)')]
    #[Ensures('$result >= 0')]
    public static function readsAKeyThatThePreconditionRequires(array $rates, string $country): int
    {
        return $rates[$country];
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Requires('$rates[$country] > 5')]
    public static function aPreconditionReadsWithoutAGuard(array $rates, string $country): int
    {
        return 1;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function aPostconditionReadsTheResultKey(array $rates, string $country): int
    {
        return $rates[$country] ?? 0;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     * @return array<string, int<0, 100000>>
     */
    #[Ensures('$result[$country] === 1')]
    public static function aPostconditionReadsAMissingKey(array $rates, string $country): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result === count($rates)')]
    public static function countsTheEntries(array $rates): int
    {
        return count($rates);
    }

    /**
     * @param non-empty-array<string, int> $rates
     */
    #[Ensures('$result >= 1')]
    public static function countsANonEmptyArray(array $rates): int
    {
        return count($rates);
    }

    /**
     * @param array<string, int> $rates
     */
    #[Ensures('$result >= 1')]
    public static function countsAnArrayThatMayBeEmpty(array $rates): int
    {
        return count($rates);
    }

    /**
     * @param array<string, int> $rates
     */
    #[Ensures('implies($result, count($rates) > 0)')]
    public static function aPresentKeyMeansANonEmptyArray(array $rates, string $country): bool
    {
        return isset($rates[$country]);
    }

    /**
     * @param array<string, int> $rates
     */
    #[Ensures('$result === array_key_exists($country, $rates)')]
    public static function issetOfAnIntValueIsTheKeyBeingThere(array $rates, string $country): bool
    {
        return isset($rates[$country]);
    }

    /**
     * @param array<string, ?int> $rates
     */
    #[Ensures('implies($result, array_key_exists($country, $rates))')]
    public static function issetImpliesTheKeyOfANullableValue(array $rates, string $country): bool
    {
        return isset($rates[$country]);
    }

    /**
     * @param array<string, ?int> $rates
     */
    #[Ensures('implies(array_key_exists($country, $rates), $result)')]
    public static function aNullValueIsNotSet(array $rates, string $country): bool
    {
        return isset($rates[$country]);
    }

    /**
     * @param array<string, ?int> $rates
     */
    #[Ensures('$result >= -1')]
    public static function coalescesANullableValue(array $rates, string $country): int
    {
        return $rates[$country] ?? -1;
    }

    /**
     * @param array<string, ?int<0, 10>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function coalescesANullableValueToAnInRangeDefault(array $rates, string $country): int
    {
        return $rates[$country] ?? 0;
    }

    /**
     * @param array<string, ?int<0, 10>> $rates
     */
    #[Pure]
    public static function readsANullableValueOfAKeyThatMayBeMissing(array $rates, string $country): ?int
    {
        return $rates[$country];
    }

    /**
     * @param array<int, int<0, 100>> $byId
     */
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function readsAnIntKeyWithADefault(array $byId, int $id): int
    {
        return $byId[$id] ?? 0;
    }

    /**
     * @param array<int, int<0, 100>> $byId
     */
    #[Ensures('$result >= 0')]
    public static function readsAnIntKeyWithoutAGuard(array $byId, int $id): int
    {
        return $byId[$id];
    }

    /**
     * @param array<int, int<0, 100>> $byId
     */
    #[Ensures('$result >= 0')]
    public static function readsALiteralIntKeyAfterAGuard(array $byId): int
    {
        if (array_key_exists(-1, $byId)) {
            return $byId[-1];
        }

        return 0;
    }

    /**
     * @param array<int<1, 12>, int<0, 100>> $byMonth
     */
    #[Ensures('$result >= 0')]
    public static function readsAKeyOfARangeThatMayMiss(array $byMonth, int $month): int
    {
        return $byMonth[$month];
    }

    /**
     * @param array<'kg'|'g', int<0, 100>> $factors
     */
    #[Ensures('$result >= 0')]
    public static function readsAKeyOfLiteralKeys(array $factors, string $unit): int
    {
        return $factors[$unit] ?? 0;
    }

    /**
     * @param array<non-empty-string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function anEmptyKeyIsNeverThere(array $rates): bool
    {
        return array_key_exists('', $rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function anEmptyKeyMayBeThere(array $rates): bool
    {
        return array_key_exists('', $rates);
    }

    /**
     * @param array<non-decimal-int-string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function aDecimalKeyIsNeverThere(array $rates): bool
    {
        return array_key_exists('12', $rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === array_key_exists("1", $rates)')]
    public static function aStringKeyThatPhpConvertsToAnIntIsTheSameKey(array $rates): bool
    {
        return array_key_exists('1', $rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Requires('array_key_exists("1", $rates)')]
    #[Ensures('$result >= 0')]
    public static function aDecimalStringKeyIsTheKeyThatPhpStoresForTheInt(array $rates): int
    {
        return $rates['1'];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Requires('array_key_exists("1", $rates)')]
    #[Ensures('$result >= 0')]
    public static function aDecimalStringKeyDoesNotImplyTheZeroPrefixedKey(array $rates): int
    {
        return $rates['01'];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('implies($result, $value >= 0 && $value <= 100)')]
    public static function searchesTheValuesOfAMap(array $rates, int $value): bool
    {
        return in_array($value, $rates, true);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function neverFindsAValueOutsideTheRange(array $rates): bool
    {
        return in_array(200, $rates, true);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function mayFindAValueInsideTheRange(array $rates): bool
    {
        return in_array(50, $rates, true);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('implies($result, count($rates) > 0)')]
    public static function findsAValueOnlyInANonEmptyMap(array $rates, int $value): bool
    {
        return in_array($value, $rates, true);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === in_array($rates[$country], $rates, true)')]
    #[Requires('array_key_exists($country, $rates)')]
    public static function aReadValueIsFoundInTheMap(array $rates, string $country): bool
    {
        return true;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    public static function inArrayWithoutStrictOnInts(array $rates, int $value): bool
    {
        return in_array($value, $rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Pure]
    public static function returnsTheMapUnchanged(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int> $rates
     * @return array<string, int<0, 100>>
     */
    #[Pure]
    public static function returnsAMapWithValuesOutsideTheRange(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return non-empty-array<string, int<0, 100>>
     */
    #[Pure]
    public static function returnsAMapThatMayBeEmptyAsNonEmpty(array $rates): array
    {
        return $rates;
    }

    /**
     * @param non-empty-array<string, int<0, 100>> $rates
     * @return non-empty-array<string, int<0, 100>>
     */
    #[Pure]
    public static function returnsANonEmptyMapUnchanged(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<non-empty-string, int<0, 100>>
     */
    #[Pure]
    public static function returnsAMapWhoseKeysMayBeEmpty(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<int, int<0, 100>> $byId
     * @return array<int, int<0, 100>>
     */
    #[Pure]
    public static function returnsAnIntKeyedMapUnchanged(array $byId): array
    {
        return $byId;
    }

    /**
     * @param array<int, int<0, 100>> $byId
     * @return array<int<0, 10>, int<0, 100>>
     */
    #[Pure]
    public static function returnsAnIntKeyedMapWithKeysOutsideTheRange(array $byId): array
    {
        return $byId;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('$result === $rates')]
    public static function comparesTheResultToTheInput(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('count($result) === count($rates) && ($result[$country] ?? 0) === ($rates[$country] ?? 0)')]
    public static function theResultAgreesWithTheInputOnAKey(array $rates, string $country): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('count($result) === 0')]
    public static function claimsTheResultIsEmpty(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, array{net: int<0, 100>, vat: int<0, 100>}> $lines
     */
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function readsAShapeValueAfterAGuard(array $lines, string $code): int
    {
        if (isset($lines[$code])) {
            return $lines[$code]['net'];
        }

        return 0;
    }

    /**
     * @param array<string, array{net: int<0, 100>, vat: int<0, 100>}> $lines
     */
    #[Ensures('$result >= 0')]
    public static function readsAShapeValueWithoutAGuard(array $lines, string $code): int
    {
        return $lines[$code]['net'];
    }

    /**
     * @param array<string, RateRow> $holders
     */
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function readsADataClassValue(array $holders, string $code): int
    {
        if (!isset($holders[$code])) {
            return 0;
        }

        return $holders[$code]->rate;
    }

    #[Ensures('$result >= 0 && $result <= 100')]
    public static function readsAMapPropertyOfADataClass(MapHolder $holder, string $code): int
    {
        return $holder->rates[$code] ?? 0;
    }

    #[Ensures('$result >= 0')]
    public static function readsAMapPropertyWithoutAGuard(MapHolder $holder, string $code): int
    {
        return $holder->rates[$code];
    }

    #[Ensures('$result === count($holder->rates)')]
    public static function countsAMapProperty(MapHolder $holder): int
    {
        return count($holder->rates);
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     */
    #[Ensures('$result >= 0')]
    public static function readsANullableMapAfterANullCheck(?array $rates, string $country): int
    {
        if ($rates === null) {
            return 0;
        }

        return $rates[$country] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     */
    #[Ensures('$result >= 0')]
    public static function countsANullableMapAfterANullCheck(?array $rates): int
    {
        return $rates === null ? 0 : count($rates);
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     */
    #[Pure]
    public static function readsANullableMapWithoutACheck(?array $rates, string $country): int
    {
        return $rates[$country] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     */
    #[Pure]
    public static function countsANullableMapWithoutACheck(?array $rates): int
    {
        return count($rates);
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     */
    #[Pure]
    public static function searchesANullableMapWithoutACheck(?array $rates): bool
    {
        return in_array(1, $rates, true);
    }

    /**
     * @param array<string, int<0, 100>>|null $rates
     */
    #[Pure]
    public static function testsAKeyOfANullableMapWithoutACheck(?array $rates): bool
    {
        return array_key_exists('a', $rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsWithAnIntKey(array $rates, int $position): int
    {
        return $rates[$position] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsWithAnIntLiteralKey(array $rates): int
    {
        return $rates[1] ?? 0;
    }

    /**
     * @param array<int, int<0, 100>> $byId
     */
    #[Pure]
    public static function readsAnIntKeyedMapWithAString(array $byId, string $id): int
    {
        return $byId[$id] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsWithAFloatKey(array $rates, float $key): int
    {
        return $rates[$key] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsWithABoolKey(array $rates, bool $key): int
    {
        return $rates[$key] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsWithANullKey(array $rates): int
    {
        return $rates[null] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsWithANullableKey(array $rates, ?string $key): int
    {
        return $rates[$key] ?? 0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function testsAnIntKeyWithArrayKeyExists(array $rates, int $key): bool
    {
        return array_key_exists($key, $rates);
    }

    /**
     * @param list<int> $items
     */
    #[Ensures('$result === ($index >= 0 && $index < count($items))')]
    public static function arrayKeyExistsOnAList(array $items, int $index): bool
    {
        return array_key_exists($index, $items);
    }

    /**
     * @param list<int> $items
     */
    #[Pure]
    public static function arrayKeyExistsOnAListWithAString(array $items, string $key): bool
    {
        return array_key_exists($key, $items);
    }

    /**
     * @param array{net: int} $totals
     */
    #[Pure]
    public static function arrayKeyExistsOnAShape(array $totals): bool
    {
        return array_key_exists('net', $totals);
    }

    #[Pure]
    public static function arrayKeyExistsOnAnInt(int $n): bool
    {
        return array_key_exists('a', $n);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function readsAnElementOfAnElement(array $rates, string $key): int
    {
        return $rates[$key][0] ?? 0;
    }

    /**
     * @param array<string, array{net: int<0, 100>}> $lines
     */
    #[Pure]
    public static function issetThroughAMapElement(array $lines, string $key): bool
    {
        return isset($lines[$key]['net']);
    }

    /**
     * @param array<string, array{net: int<0, 100>}> $lines
     */
    #[Pure]
    public static function coalescesThroughAMapElement(array $lines, string $key): int
    {
        return $lines[$key]['net'] ?? 0;
    }

    /**
     * @param array<int|string, int> $mixed
     */
    #[Pure]
    public static function aMapWithMixedKeys(array $mixed): int
    {
        return count($mixed);
    }

    /**
     * @param array<array-key, int> $anyKey
     */
    #[Pure]
    public static function aMapWithArrayKeys(array $anyKey): int
    {
        return count($anyKey);
    }

    /**
     * @param array<mixed> $untyped
     */
    #[Pure]
    public static function anUntypedArray(array $untyped): int
    {
        return count($untyped);
    }

    /**
     * @param array<numeric-string, int> $numeric
     */
    #[Pure]
    public static function aMapWithNumericStringKeys(array $numeric): int
    {
        return count($numeric);
    }

    /**
     * @param array<string, float> $rates
     */
    #[Pure]
    public static function aMapOfFloatsAsAnInput(array $rates): int
    {
        return count($rates);
    }

    /**
     * @param array<string, ?float> $rates
     */
    #[Pure]
    public static function aMapOfNullableFloatsAsAnInput(array $rates): int
    {
        return count($rates);
    }

    /**
     * @param array<string, list<int>> $lists
     */
    #[Pure]
    public static function aMapOfLists(array $lists): int
    {
        return count($lists);
    }

    /**
     * @param array<string, array<string, int>> $maps
     */
    #[Pure]
    public static function aMapOfMaps(array $maps): int
    {
        return count($maps);
    }

    /**
     * @param array<string, int|string> $values
     */
    #[Pure]
    public static function aMapOfUnions(array $values): int
    {
        return count($values);
    }

    /**
     * @param list<array<string, int>> $maps
     */
    #[Pure]
    public static function aListOfMaps(array $maps): int
    {
        return count($maps);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesTwoMapsWithIdentity(array $rates, array $other): bool
    {
        return $rates === $other;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Pure]
    public static function comparesTwoMapsLoosely(array $rates, array $other): bool
    {
        return $rates == $other;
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
     */
    #[Pure]
    public static function appendsToAMap(array $rates): int
    {
        $rates[] = 1;

        return count($rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function writesToAMapParameter(array $rates, string $country): int
    {
        $rates[$country] = 1;

        return count($rates);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function spreadsAMap(array $rates): int
    {
        $copy = [...$rates];

        return count($copy);
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Pure]
    public static function aMapAsACondition(array $rates): int
    {
        return $rates ? 1 : 0;
    }

    /**
     * @param array<literal-string, int<0, 100>> $rates
     */
    #[Pure]
    public static function acceptsLiteralStringKeysAsAnInput(array $rates): int
    {
        return count($rates);
    }
    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<literal-string, int<0, 100>>
     */
    #[Pure]
    public static function returnsLiteralStringKeys(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<lowercase-string, int<0, 100>> $rates
     */
    #[Pure]
    public static function keysOfAnotherStringKind(array $rates): int
    {
        return count($rates);
    }
}

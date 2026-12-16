<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Arrays built in the method: literals with int keys, string-keyed literals that become maps where a map is needed,
 * and writes with `$array[$key] = $value`. Each way to leave the subset has a reason.
 */
final class MapWriteFixture
{

    /**
     * @return array<string, float|string>
     */
    #[Ensures('count($result) === 3 && is_float($result["kg"]) && $result["unit"] === "kg"')]
    public static function summary(float $kilograms): array
    {
        return ['kg' => $kilograms, 'lb' => $kilograms * 2.20462262185, 'unit' => 'kg'];
    }

    /**
     * @return array<string, float|string>
     */
    #[Pure]
    public static function summaryBroken(float $kilograms, string $label): array
    {
        $result = ['kg' => $kilograms, 'unit' => 'kg'];
        $result[$label] = $kilograms * 2.20462262185;

        return $result;
    }

    /**
     * @param non-decimal-int-string $label
     * @return array<string, float|string>
     */
    #[Ensures('count($result) >= 2 && count($result) <= 3')]
    public static function summaryWithADeclaredLabel(float $kilograms, string $label): array
    {
        $result = ['kg' => $kilograms, 'unit' => 'kg'];
        $result[$label] = $kilograms * 2.20462262185;

        return $result;
    }

    /**
     * @return array<string, float|string>
     */
    #[Requires('!is_numeric($label)')]
    #[Ensures('count($result) >= 2')]
    public static function summaryWithACheckedLabel(float $kilograms, string $label): array
    {
        $result = ['kg' => $kilograms, 'unit' => 'kg'];
        $result[$label] = $kilograms * 2.20462262185;

        return $result;
    }

    /**
     * @return array<string, float|string>
     */
    #[Requires('is_finite($kilograms) && !is_numeric($label)')]
    #[Ensures('$result["kg"] === $kilograms')]
    public static function aLabelThatOverwritesAKey(float $kilograms, string $label): array
    {
        $result = ['kg' => $kilograms, 'unit' => 'kg'];
        $result[$label] = 'x';

        return $result;
    }

    /**
     * @return array{net: int, vat: int}
     */
    #[Ensures('$result["net"] === $net && $result["vat"] === $vat')]
    public static function buildsAShapeFieldByField(int $net, int $vat): array
    {
        $totals = [];
        $totals['net'] = $net;
        $totals['vat'] = $vat;

        return $totals;
    }

    /**
     * @return array{net: int}
     */
    #[Ensures('$result["net"] === 2')]
    public static function overwritesAShapeField(): array
    {
        $totals = ['net' => 1];
        $totals['net'] = 2;

        return $totals;
    }

    /**
     * @return array{net: string}
     */
    #[Ensures('$result["net"] === "two"')]
    public static function overwritesAShapeFieldWithAnotherType(): array
    {
        $totals = ['net' => 1];
        $totals['net'] = 'two';

        return $totals;
    }

    /**
     * @param int<0, 1000> $net
     * @return array{net: int, vat: int}
     */
    #[Ensures('$result["net"] === $net + 5')]
    public static function overwritesAShapeFieldWithTheWrongValue(int $net): array
    {
        $totals = ['net' => $net, 'vat' => 0];
        $totals['net'] = $net + 4;

        return $totals;
    }

    /**
     * @param int<0, 1000> $net
     * @param int<0, 1000> $vat
     * @return array{net: int, vat: int}
     */
    #[Ensures('$result["net"] === $net + $vat && $result["vat"] === $vat')]
    public static function addsToAShapeField(int $net, int $vat): array
    {
        $totals = ['net' => $net, 'vat' => $vat];
        $totals['net'] += $vat;

        return $totals;
    }

    /**
     * @param non-decimal-int-string $unit
     * @return array<string, float>
     */
    #[Requires('is_finite($factor)')]
    #[Ensures('count($result) === 1 && $result[$unit] === $factor')]
    public static function buildsAMapWithAKey(string $unit, float $factor): array
    {
        $factors = [];
        $factors[$unit] = $factor;

        return $factors;
    }

    /**
     * @return array<string, float>
     */
    #[Pure]
    public static function buildsAMapWithAnUncheckedKey(string $unit, float $factor): array
    {
        $factors = [];
        $factors[$unit] = $factor;

        return $factors;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     * @return array<string, int>
     */
    #[Ensures('count($result) >= 1 && count($result) <= 2')]
    public static function twoKeysGiveOneOrTwoEntries(string $first, string $second): array
    {
        $counts = [];
        $counts[$first] = 1;
        $counts[$second] = 2;

        return $counts;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     * @return array<string, int>
     */
    #[Ensures('count($result) === 2')]
    public static function twoKeysMayBeTheSame(string $first, string $second): array
    {
        $counts = [];
        $counts[$first] = 1;
        $counts[$second] = 2;

        return $counts;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     * @return array<string, int>
     */
    #[Ensures('$result[$second] === 2 && implies($first === $second, count($result) === 1)')]
    public static function theLastWriteOfAKeyWins(string $first, string $second): array
    {
        $counts = [];
        $counts[$first] = 1;
        $counts[$second] = 2;

        return $counts;
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Pure]
    public static function readsAKeyThatWasNotWritten(string $first, string $second): int
    {
        $counts = [];
        $counts[$first] = 1;

        return $counts[$second];
    }

    /**
     * @param non-decimal-int-string $key
     */
    #[Pure]
    public static function readsALiteralKeyThatWasNotWritten(string $key): int
    {
        $counts = [];
        $counts[$key] = 1;

        return $counts['total'];
    }

    #[Pure]
    public static function readsAnIntKeyThatWasNotWritten(int $first, int $second): string
    {
        $names = [];
        $names[$first] = 'a';

        return $names[$second];
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     */
    #[Ensures('$result === 1')]
    public static function aWriteToACopyDoesNotChangeTheOriginal(string $first, string $second): int
    {
        $counts = [];
        $counts[$first] = 1;
        $copy = $counts;
        $copy[$second] = 2;

        return count($counts);
    }

    /**
     * @return array<int, string>
     */
    #[Ensures('count($result) === 1 && $result[$id] === $name')]
    public static function buildsAnIntKeyedMap(int $id, string $name): array
    {
        $names = [];
        $names[$id] = $name;

        return $names;
    }

    /**
     * @return array<int, string>
     */
    #[Ensures('count($result) === 2 && $result[5] === "a" && $result[-1] === "b" && array_key_exists(5, $result)')]
    public static function anIntKeyedLiteral(): array
    {
        return [5 => 'a', -1 => 'b'];
    }

    /**
     * @return array<int, string>
     */
    #[Ensures('count($result) === 3')]
    public static function anIntKeyedLiteralClaimedToHaveThreeKeys(): array
    {
        return [5 => 'a', -1 => 'b'];
    }

    /**
     * @return array<int, string>
     */
    #[Ensures('count($result) === 1 && $result[5] === "b"')]
    public static function overwritesAnIntKey(): array
    {
        $names = [5 => 'a'];
        $names[5] = 'b';

        return $names;
    }

    /**
     * @return array<int, int>
     */
    #[Ensures('count($result) === 2 && $result[1] === 10 && $result[2] === 20')]
    public static function addsToAnIntKey(int $amount): array
    {
        $totals = [1 => 5, 2 => 20];
        $totals[1] += 5;

        return $totals;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('$result[$key] === 3')]
    public static function addsToAKeyThatWasJustWritten(string $key): array
    {
        $totals = [];
        $totals[$key] = 1;
        $totals[$key] += 2;

        return $totals;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('$result[$key] === 5')]
    public static function setsAKeyOnlyIfItIsMissing(string $key): array
    {
        $totals = [];
        $totals[$key] ??= 5;
        $totals[$key] ??= 7;

        return $totals;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Pure]
    public static function addsToAKeyThatMayBeMissing(string $key, bool $known): array
    {
        $totals = [];
        if ($known) {
            $totals[$key] = 1;
        }
        $totals[$key] += 2;

        return $totals;
    }

    /**
     * @param 'g'|'kg' $unit
     */
    #[Ensures('$result >= 1')]
    public static function readsATableWithAKey(string $unit): int
    {
        $table = ['g' => 1, 'kg' => 1000];

        return $table[$unit];
    }

    /**
     * @param 'g'|'kg'|'oz' $unit
     */
    #[Pure]
    public static function readsATableWithAKeyThatIsNotThere(string $unit): int
    {
        $table = ['g' => 1, 'kg' => 1000];

        return $table[$unit];
    }

    /**
     * @return int<0, 1000>
     */
    #[Pure]
    public static function readsATableWithADefault(string $unit): int
    {
        $table = ['g' => 1, 'kg' => 1000];

        return $table[$unit] ?? 0;
    }

    #[Ensures('$result === ($unit === "g" || $unit === "kg")')]
    public static function testsTheKeysOfATable(string $unit): bool
    {
        $table = ['g' => 1, 'kg' => 1000];

        return array_key_exists($unit, $table);
    }

    #[Ensures('$result === 2')]
    public static function countsALiteral(): int
    {
        $table = ['g' => 1, 'kg' => 1000];

        return count($table);
    }

    #[Ensures('$result === true')]
    public static function searchesTheValuesOfALiteral(): bool
    {
        $table = ['g' => 1, 'kg' => 1000];

        return in_array(1000, $table, true);
    }

    /**
     * @return array<string, float>
     */
    #[Ensures('count($result) === 2 && array_key_exists("kg", $result)')]
    public static function returnsALiteralAsAMap(): array
    {
        return ['kg' => 1.0, 'g' => 0.001];
    }

    /**
     * @return array<string, int>
     */
    #[Ensures('count($result) === 0')]
    public static function returnsAnEmptyMap(): array
    {
        return [];
    }

    /**
     * @return array<string, int>
     */
    #[Ensures('count($result) === 0')]
    public static function returnsAnEmptyMapThatWasAssigned(): array
    {
        $counts = [];

        return $counts;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('count($result) <= 1 && implies($flag, $result[$key] === 1)')]
    public static function writesInOneBranch(bool $flag, string $key): array
    {
        $counts = [];
        if ($flag) {
            $counts[$key] = 1;
        }

        return $counts;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('count($result) === 1')]
    public static function writesInOneBranchAndClaimsItAlways(bool $flag, string $key): array
    {
        $counts = [];
        if ($flag) {
            $counts[$key] = 1;
        }

        return $counts;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('$result[$key] >= 1 && $result[$key] <= 2')]
    public static function writesInBothBranches(bool $flag, string $key): array
    {
        $counts = [];
        if ($flag) {
            $counts[$key] = 1;
        } else {
            $counts[$key] = 2;
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    #[Pure]
    public static function appendsToAMapBuiltHere(int $value): array
    {
        $counts = ['a' => 1];
        $counts[] = $value;

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    #[Pure]
    public static function appendsToAMapOfWrittenKeys(string $key, int $value): array
    {
        $counts = [];
        $counts[$key] = 1;
        $counts[] = $value;

        return $counts;
    }

    /**
     * @param array<string, int> $counts
     */
    #[Pure]
    public static function unsetsAKey(array $counts, string $key): int
    {
        unset($counts[$key]);

        return count($counts);
    }

    /**
     * @param array<string, int> $counts
     */
    #[Pure]
    public static function writesToAnInputMap(array $counts, string $key): int
    {
        $counts[$key] = 1;

        return count($counts);
    }

    /**
     * @param array<string, int> $counts
     */
    #[Pure]
    public static function writesToACopyOfAnInputMap(array $counts, string $key): int
    {
        $copy = $counts;
        $copy['a'] = 1;

        return count($copy);
    }

    /**
     * @param array{net: int, vat: int} $totals
     */
    #[Pure]
    public static function writesToAnInputShape(array $totals): int
    {
        $totals['net'] = 1;

        return count($totals);
    }

    /**
     * @param array<int, int> $counts
     */
    #[Pure]
    public static function addsToAnInputMap(array $counts): int
    {
        $counts[1] += 1;

        return 0;
    }

    #[Pure]
    public static function writesToAnUndefinedVariable(string $key): int
    {
        $missing[$key] = 1;

        return 0;
    }

    #[Pure]
    public static function writesToANestedKey(string $key): int
    {
        $counts = ['a' => 1];
        $counts[$key][$key] = 1;

        return 0;
    }

    #[Pure]
    public static function writesAnIntKeyIntoAStringMap(int $id): int
    {
        $counts = ['a' => 1];
        $counts[$id] = 2;

        return 0;
    }

    #[Pure]
    public static function writesAStringKeyIntoAnIntMap(int $id, string $key): int
    {
        $counts = [];
        $counts[$id] = 1;
        $counts[$key] = 2;

        return 0;
    }

    #[Pure]
    public static function writesAFloatKey(float $key): int
    {
        $counts = [];
        $counts[$key] = 1;

        return 0;
    }

    #[Pure]
    public static function writesABoolKey(bool $key): int
    {
        $counts = [];
        $counts[$key] = 1;

        return 0;
    }

    #[Pure]
    public static function writesADecimalStringKeyToAnEmptyArray(): int
    {
        $counts = [];
        $counts['5'] = 1;

        return 0;
    }

    #[Pure]
    public static function writesADecimalStringKeyToAShape(): int
    {
        $counts = ['a' => 1];
        $counts['5'] = 1;

        return 0;
    }

    #[Pure]
    public static function writesADecimalStringKeyToAMap(string $key): int
    {
        $counts = [];
        $counts[$key] = 1;
        $counts['5'] = 1;

        return 0;
    }

    #[Pure]
    public static function writesAValueOfAnotherTypeToAMap(string $key): int
    {
        $counts = [];
        $counts[$key] = 1.5;
        $counts[$key] = 'x';

        return 0;
    }

    #[Pure]
    public static function writesAnArrayIntoAMap(string $key): int
    {
        $counts = [];
        $counts[$key] = [1, 2];

        return 0;
    }

    #[Pure]
    public static function writesNullIntoAMap(string $key): int
    {
        $counts = [];
        $counts[$key] = null;

        return 0;
    }

    #[Pure]
    public static function writesNullIntoAShape(): int
    {
        $counts = [];
        $counts['a'] = null;

        return 0;
    }

    #[Pure]
    public static function aLiteralMixingIntAndStringKeys(): int
    {
        $mixed = [1 => 'a', 'b' => 'c'];

        return 0;
    }

    #[Pure]
    public static function aLiteralWithADecimalStringKey(): int
    {
        $mixed = ['1' => 'a'];

        return 0;
    }

    #[Pure]
    public static function aLiteralWithADuplicateIntKey(): int
    {
        $keyed = [1 => 'a', 1 => 'b'];

        return 0;
    }

    #[Pure]
    public static function aLiteralWithValuesOfTwoTypes(): int
    {
        $keyed = [1 => 'a', 2 => 3];

        return 0;
    }

    #[Pure]
    public static function aLiteralWithMixedAndNullValues(): int
    {
        $keyed = [1 => 'a', 2 => 3, 3 => null];

        return 0;
    }

    #[Pure]
    public static function aLiteralWithArrayValues(): int
    {
        $keyed = [1 => [1], 2 => [2]];

        return 0;
    }

    #[Pure]
    public static function aLiteralWithOnlyNullValues(): int
    {
        $keyed = [1 => null];

        return 0;
    }

    /**
     * @return array<string, float|string>
     */
    #[Pure]
    public static function aTableReturnedAsAnotherMapType(): array
    {
        return ['a' => 1.5, 'b' => 2];
    }

    /**
     * @return array<string, float>
     */
    #[Pure]
    public static function aMapWhoseValuesDoNotFitTheReturnType(): array
    {
        return ['a' => 1.5, 'b' => 'x'];
    }

    #[Ensures('$result === 0')]
    public static function readsAnEmptyArrayWithAStringKey(string $key): int
    {
        $a = [];

        return $a[$key] ?? 0;
    }

    #[Ensures('$result === 0')]
    public static function readsAnEmptyArrayWithADividedKey(int $x): int
    {
        $a = [];

        return $a[intdiv(10, $x)] ?? 0;
    }

    #[Ensures('$result === 0')]
    public static function readsAnEmptyArrayWithAModuloKey(int $x): int
    {
        $a = [];

        return $a[10 % $x] ?? 0;
    }

    /**
     * @param list<int> $list
     */
    #[Ensures('$result === 0')]
    public static function readsAnEmptyArrayWithAKeyThatMayBeMissing(array $list): int
    {
        $a = [];

        return $a[$list[5]] ?? 0;
    }

    #[Ensures('$result === 0')]
    public static function readsAnEmptyArrayWithAFloatKey(float $f): int
    {
        $a = [];

        return $a[$f] ?? 0;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('$result["k"] >= 1')]
    public static function aLiteralThenAVariableKeyWriteInOneBranch(bool $flag, string $key): array
    {
        $a = ['k' => 1];
        if ($flag) {
            $a[$key] = 2;
        }

        return $a;
    }

    /**
     * @return array<string, int>
     */
    #[Pure]
    public static function twoLiteralsWithKeysInADifferentOrder(bool $flag): array
    {
        $a = $flag ? ['x' => 1, 'y' => 2] : ['y' => 2, 'x' => 1];

        return $a;
    }

    /**
     * @return array{a: int}
     */
    #[Pure]
    public static function writesToAShapeThatIsNotOneLiteral(bool $flag): array
    {
        $t = $flag ? ['a' => 1] : ['a' => 2];
        $t['a'] = 3;

        return $t;
    }

    /**
     * `$counts[$key]++` is `$counts[$key] = $counts[$key] + 1`, which PHP computes the same way on an int or a float.
     *
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Ensures('$result[$key] === 2')]
    public static function incrementsAKey(string $key): array
    {
        $counts = [];
        $counts[$key] = 1;
        $counts[$key]++;

        return $counts;
    }

    /**
     * @return array<string, float>
     */
    #[Ensures('$result["kg"] === 2.5 && $result["g"] === -0.5')]
    public static function incrementsAndDecrementsFloatValues(): array
    {
        $weights = ['kg' => 1.5, 'g' => 0.5];
        $weights['kg']++;
        --$weights['g'];

        return $weights;
    }

    /**
     * @return array<string, int>
     */
    #[Pure]
    public static function incrementsAKeyPastTheIntRange(int $n): array
    {
        $counts = ['n' => $n];
        $counts['n']++;

        return $counts;
    }

    /**
     * PHP warns "Undefined array key" and stores 1.
     *
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Pure]
    public static function incrementsAKeyThatMayBeMissing(string $key, bool $known): array
    {
        $counts = [];
        if ($known) {
            $counts[$key] = 1;
        }
        $counts[$key]++;

        return $counts;
    }

    /**
     * PHP increments 'x' to 'y' with a deprecation, which is not `+ 1`.
     *
     * @return array<string, string>
     */
    #[Pure]
    public static function incrementsAStringValue(): array
    {
        $labels = ['a' => 'x'];
        $labels['a']++;

        return $labels;
    }

    /**
     * PHP leaves a bool unchanged with a warning, which is not `+ 1`.
     *
     * @return array<string, bool>
     */
    #[Pure]
    public static function incrementsABoolValue(): array
    {
        $flags = ['on' => true];
        $flags['on']++;

        return $flags;
    }

    /**
     * @param list<int<0, 3>> $values
     * @return array<int, int>
     */
    #[Requires('count($values) <= 3')]
    #[Ensures('count($result) <= count($values) && implies(count($values) > 0, $result[$values[0]] >= 1)')]
    public static function countsInALoop(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param list<int<0, 3>> $values
     * @return array<int, int>
     */
    #[Requires('count($values) <= 3')]
    #[Ensures('implies(count($values) > 0, array_key_exists($values[0], $result) && $result[$values[0]] >= 1)')]
    public static function countsInALoopWithAnIncrement(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $counts[$value] ??= 0;
            $counts[$value]++;
        }

        return $counts;
    }

    /**
     * @param list<int<0, 3>> $values
     * @return array<int, int>
     */
    #[Requires('count($values) <= 3')]
    #[Ensures('count($result) === count($values)')]
    public static function countsInALoopClaimedDistinct(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        return $counts;
    }
}

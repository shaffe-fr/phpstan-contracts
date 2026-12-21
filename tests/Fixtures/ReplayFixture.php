<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;
use PhpstanContracts\Attribute\Throws;

/**
 * Every public method here is refuted; the private ones are helpers that they
 * call. The replay test runs each public method in PHP with the values of the
 * reported counterexample and checks that PHP agrees with Z3.
 */
final class ReplayFixture
{
    private const array REPLAY_FACTORS = ['kg' => 1000.0, 'g' => 1.0];

    #[Ensures('$result === ($flag > 0)')]
    public static function intAsACondition(int $flag): bool
    {
        return $flag ? true : false;
    }

    /**
     * A row that a query returns, read through an object shape.
     *
     * @param object{allow_custom_price: int<0, 1>, used: int<0, 1000>} $code
     */
    #[Ensures('implies($code->allow_custom_price === 1, $result)')]
    public static function rowOfAQuery(object $code): bool
    {
        return $code->allow_custom_price === 1 && $code->used < 1000;
    }

    /**
     * @param array<int, int<0, 100>> $stock
     */
    #[Requires('count($stock) <= 3')]
    #[Ensures('$result <= 100')]
    public static function totalOfAMap(array $stock): int
    {
        $total = 0;
        foreach ($stock as $quantity) {
            $total += $quantity;
        }

        return $total;
    }

    /**
     * The first key whose quantity is zero, in the order of the keys.
     *
     * @param array<int, int<0, 5>> $stock
     */
    #[Requires('count($stock) <= 3')]
    #[Ensures('$result === -1')]
    public static function firstKeyOutOfStock(array $stock): int
    {
        foreach ($stock as $sku => $quantity) {
            if ($quantity === 0) {
                return $sku;
            }
        }

        return -1;
    }

    /**
     * @param list<int<0, 1000000>> $lineTotals
     * @param int<0, 100> $percent
     * @return list<int>
     */
    #[Requires('count($lineTotals) <= 4')]
    #[Ensures('all($result, fn (int $i): bool => $result[$i] <= $lineTotals[$i])')]
    public static function eachLineWithinItsTotal(array $lineTotals, int $percent): array
    {
        $parts = [];
        foreach ($lineTotals as $lineTotal) {
            $parts[] = intdiv($lineTotal * $percent, 100) + 1;
        }

        return $parts;
    }

    /**
     * @param list<int<-1000, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 4')]
    #[Ensures('$result === count_if($amounts, fn (int $i): bool => $amounts[$i] < 0)')]
    public static function countOfNegatives(array $amounts): int
    {
        $count = 0;
        foreach ($amounts as $amount) {
            if ($amount <= 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param int<0, 100000000> $totalItems
     * @param int<1, 1000> $perPage
     */
    #[Ensures('$totalItems === 0 || ($result - 1) * $perPage < $totalItems')]
    public static function pageCount(int $totalItems, int $perPage): int
    {
        return intdiv($totalItems, $perPage) + 1;
    }

    /**
     * @param int<-1000000000, 1000000000> $net
     * @param int<0, 3000> $rate
     */
    #[Ensures('abs($result * 10000 - $net * $rate) <= 5000')]
    public static function vat(int $net, int $rate): int
    {
        return intdiv($net * $rate + 5000, 10000);
    }

    /**
     * @param int<0, 100> $discount
     * @param int<0, 1000> $nights
     */
    #[Ensures('$result >= 0')]
    public static function negativeTotal(int $discount, int $nights): int
    {
        return $nights * 10 - ($discount + 5) * $nights;
    }

    #[Ensures('$result >= 0.0')]
    public static function absoluteValue(float $x): float
    {
        return abs($x);
    }

    #[Ensures('$result === $a + ($b + $c)')]
    public static function regrouped(float $a, float $b, float $c): float
    {
        return ($a + $b) + $c;
    }

    #[Ensures('is_finite($result)')]
    public static function midpoint(float $low, float $high): float
    {
        return ($low + $high) * 0.5;
    }

    #[Ensures('implies($result, str_ends_with($file, ".png") || str_ends_with($file, ".jpg"))')]
    public static function allowedImage(string $file): bool
    {
        return str_contains($file, '.png') || str_contains($file, '.jpg');
    }

    #[Ensures('!str_starts_with($result, "/")')]
    public static function storageKey(string $tenant, string $name): string
    {
        return $tenant . '/' . $name;
    }

    #[Ensures('strlen($result) === strlen($a)')]
    public static function concatenation(string $a, string $b): string
    {
        return $a . $b;
    }

    /** @param int<1, 1000>|null $limit */
    #[Ensures('$result >= 1 && $result <= 100')]
    public static function forgottenClamp(?int $limit): int
    {
        return $limit ?? 20;
    }

    #[Ensures('$result === ($a ?? 0) + 1')]
    public static function nullableArithmetic(?bool $flag, ?int $a): int
    {
        return $a === null ? 1 : $a + 2;
    }

    #[Ensures('$result === $left')]
    public static function booleanLogic(bool $left, bool $right): bool
    {
        return $left && $right;
    }

    /** @param int<0, 20> $n */
    #[Ensures('$result >= 0')]
    public static function minimumThenSubtraction(int $n): int
    {
        return min($n, 10) - 5;
    }

    #[Ensures('$result === 0')]
    public static function moduloKeepsTheSignOfTheDividend(int $a): int
    {
        return $a % 3;
    }

    #[Ensures('$result === 0')]
    public static function truncatedQuotient(int $a): int
    {
        return intdiv($a, 3);
    }

    #[Ensures('$result === 1999')]
    public static function priceToCents(): int
    {
        return (int) floor(19.99 * 100.0);
    }

    #[Ensures('$result > 0')]
    public static function enumValue(Level $level): int
    {
        return $level->value - 1;
    }

    #[Pure]
    public static function overflow(int $a, int $b): int
    {
        return $a * $b;
    }

    /** @param int<0, 1000> $days */
    #[Ensures('strlen($result) === 7')]
    public static function delayLabel(int $days): string
    {
        return $days . ' jours';
    }

    #[Ensures('$result === ($n === 1)')]
    public static function inArrayWithoutStrict(int $n): bool
    {
        return in_array($n, [1, 2.0]);
    }

    #[Pure]
    public static function overflowInACall(int $x): int
    {
        return self::twice($x);
    }

    /** The argument is the caller's parameter of the same name, so the replay can evaluate the precondition. */
    #[Pure]
    public static function brokenPreconditionOfACall(int $x): int
    {
        return self::halve($x);
    }

    #[Pure]
    public static function undeclaredThrow(int $n): int
    {
        if ($n > 10) {
            throw new \LogicException('Too large.');
        }

        return $n;
    }

    #[Throws(\InvalidArgumentException::class, when: '$x < 0')]
    #[Throws(\RangeException::class, when: '$x < 10')]
    public static function anotherClassThrownUnderACondition(int $x): int
    {
        if ($x < 10) {
            throw new \RangeException('Small.');
        }

        return $x;
    }

    #[Throws(\InvalidArgumentException::class, when: '$x < 0')]
    public static function factoryThrownOutsideItsCondition(int $x): int
    {
        if ($x < 10) {
            throw ReplayFactoryException::forValue($x);
        }

        return $x;
    }

    #[Throws(ReplayFactoryException::class, when: '$n < 0 || $n > 100')]
    public static function factoryGuardThatLetsTheLastValueThrough(int $n): int
    {
        if ($n < 0 || $n > 101) {
            throw ReplayFactoryException::forValue($n);
        }

        return $n;
    }

    #[Throws(\InvalidArgumentException::class, when: '$n < 0 || $n > 100')]
    public static function guardThatLetsTheLastValueThrough(int $n): int
    {
        if ($n < 0 || $n > 101) {
            throw new \InvalidArgumentException('Out of range.');
        }

        return $n;
    }

    /**
     * @param int<0, 1000> $gross
     * @return array{net: int, vat: int}
     */
    #[Ensures('$result["net"] + $result["vat"] === $gross')]
    public static function shapeThatLosesACent(int $gross): array
    {
        return ['net' => $gross, 'vat' => 1];
    }

    /**
     * The type declares total before label, the literal writes label first.
     *
     * @param array{total: int<0, 100>, label: string} $order
     * @return array{total: int<0, 101>, label: string}
     */
    #[Ensures('$result["total"] === $order["total"] + 1')]
    public static function shapeInAnotherKeyOrder(array $order): array
    {
        return ['label' => $order['label'], 'total' => $order['total']];
    }

    /**
     * @param array{note: ?string} $entry
     */
    #[Ensures('$result !== "none"')]
    public static function nullableFieldOfAShape(array $entry): string
    {
        return $entry['note'] ?? 'none';
    }

    /**
     * @param array{net: int, vat: int} $totals
     */
    #[Pure]
    public static function overflowOnShapeFields(array $totals): int
    {
        return $totals['net'] + $totals['vat'];
    }

    /**
     * @param list<int<0, 10000000>> $amounts
     */
    #[Ensures('$result >= 0')]
    public static function readsWithAWrongGuard(array $amounts, int $index): int
    {
        if ($index >= 0 && $index <= count($amounts)) {
            return $amounts[$index];
        }

        return 0;
    }

    /**
     * @param list<int> $items
     */
    #[Pure]
    public static function readsTheFirstElementWithoutAGuard(array $items): int
    {
        return $items[0];
    }

    /**
     * @param list<int> $items
     */
    #[Ensures('$result === count($items)')]
    public static function countsOneTooMany(array $items): int
    {
        return count($items) + 1;
    }

    /**
     * @param list<int> $items
     * @return list<int>
     */
    #[Ensures('count($result) === count($items) + 2')]
    public static function appendsOnlyOnce(array $items, int $item): array
    {
        return [...$items, $item];
    }

    /**
     * @param list<?int> $items
     */
    #[Ensures('implies($index >= 0 && $index < count($items), $result === $items[$index])')]
    public static function coalescesAnElementThatIsNull(array $items, int $index): int
    {
        return $items[$index] ?? 0;
    }

    /**
     * @param list<?int> $items
     */
    #[Ensures('implies($index >= 0 && $index < count($items), $result)')]
    public static function issetIsFalseForANullElement(array $items, int $index): bool
    {
        return isset($items[$index]);
    }

    /**
     * @param list<string> $names
     */
    #[Ensures('$result !== ""')]
    public static function defaultsToTheEmptyString(array $names): string
    {
        return $names[0] ?? '';
    }

    /**
     * @param list<ReplayStatus> $statuses
     * @return list<ReplayStatus>
     */
    #[Ensures('count($result) === 0 || $result[0] === ReplayStatus::Active')]
    public static function returnsTheStatusesItWasGiven(array $statuses): array
    {
        return $statuses;
    }

    /**
     * @return list<float>
     */
    #[Ensures('count($result) === 3')]
    public static function aLiteralOfFloatsWithTheWrongLength(): array
    {
        return [-0.0, NAN];
    }

    /**
     * @param array{items: list<int>, label: string} $order
     */
    #[Ensures('$result === $order["label"]')]
    public static function aShapeHoldingAList(array $order): string
    {
        return count($order['items']) === 0 ? 'none' : $order['label'];
    }

    /**
     * NAN is equal to nothing, itself included.
     */
    #[Ensures('$result')]
    public static function aFloatIsNotFoundInItsOwnList(float $x): bool
    {
        $items = [$x];

        return in_array($x, $items, true);
    }

    /**
     * -0.0 is found as 0.0.
     */
    #[Ensures('!$result')]
    public static function zeroIsFoundInAListOfZero(float $x): bool
    {
        $items = [0.0];

        return in_array($x, $items, true);
    }

    /**
     * @param list<?int> $items
     */
    #[Ensures('!$result')]
    public static function aNullIsFoundInAListOfNullableInts(array $items): bool
    {
        return in_array(null, $items, true);
    }

    /**
     * @param list<int> $first
     * @param list<int> $second
     */
    #[Ensures('!$result')]
    public static function twoListsCanBeIdentical(array $first, array $second): bool
    {
        return $first === $second;
    }

    /**
     * @param list<int> $items
     */
    #[Ensures('count($items) < 3')]
    public static function claimsEveryListIsShort(array $items): int
    {
        return count($items);
    }

    /**
     * Z3 picks the length of the list freely: its first model for this check is a list of thousands
     * of elements, so what is printed, and replayed here, is the model of the bounded re-run.
     *
     * @param list<int> $items
     */
    #[Ensures('!$result')]
    public static function aNeedleIsFoundInALongList(array $items, int $n): bool
    {
        return in_array($n, $items, true);
    }

    /**
     * @param list<int<0, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('$result <= 2000')]
    public static function loopSumPastItsClaim(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
        }
        return $total;
    }
    /**
     * Splits an even discount over two lines and loses a cent when it is odd.
     *
     * @param list<int<1, 100>> $lines
     * @param int<0, 100000> $discountCents
     * @return list<int<0, 100000>>
     */
    #[Requires('count($lines) === 2')]
    #[Ensures('$result[0] + $result[1] === $discountCents')]
    public static function loopSplitLosesACent(array $lines, int $discountCents): array
    {
        $share = intdiv($discountCents, count($lines));
        $parts = [];
        foreach ($lines as $line) {
            $parts[] = $share;
        }
        return $parts;
    }
    /**
     * @param list<int<0, 100>> $items
     */
    #[Requires('count($items) <= 3')]
    #[Ensures('$result === count($items)')]
    public static function loopBreaksOneElementTooEarly(array $items): int
    {
        $visited = 0;
        foreach ($items as $index => $item) {
            $visited += 1;
            if ($index === 1) {
                break;
            }
        }
        return $visited;
    }
    /**
     * @param list<int<0, 100>> $items
     */
    #[Requires('count($items) <= 3')]
    #[Ensures('$result === -1 || $result >= 60')]
    public static function loopReturnsTheWrongElement(array $items): int
    {
        foreach ($items as $item) {
            if ($item > 50) {
                return $item;
            }
        }
        return -1;
    }
    /**
     * @param list<int<0, 100>> $items
     * @return list<int<60, 100>>
     */
    #[Requires('count($items) <= 3')]
    public static function loopFilterBreaksTheElementRange(array $items): array
    {
        $kept = [];
        foreach ($items as $item) {
            if ($item > 50) {
                $kept[] = $item;
            }
        }
        return $kept;
    }
    /**
     * @param list<int<0, 4000000000000000000>> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    public static function loopSumOverflows(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
        }
        return $total;
    }
    /**
     * @param list<int<0, 100>> $items
     */
    #[Requires('count($items) <= 3')]
    public static function loopReadsTheNextElementUnguarded(array $items): int
    {
        $total = 0;
        foreach ($items as $index => $item) {
            $total += $items[$index + 1];
        }
        return $total;
    }
    /**
     * @param list<int<0, 1000>> $quantities
     */
    #[Requires('count($quantities) <= 3')]
    public static function loopThrowsFromTheSecondElementWithoutSayingSo(array $quantities): int
    {
        $total = 0;
        foreach ($quantities as $index => $quantity) {
            if ($quantity === 0 && $index > 0) {
                throw new \InvalidArgumentException('A quantity is zero.');
            }
            $total += $quantity;
        }
        return $total;
    }
    /**
     * Never throws for the first element, so `[0]` returns although the declaration says it throws.
     *
     * @param list<int<0, 1000>> $quantities
     */
    #[Requires('count($quantities) <= 3')]
    #[Throws(\InvalidArgumentException::class, when: 'in_array(0, $quantities, true)')]
    public static function loopThrowsOnlyFromTheSecondElement(array $quantities): int
    {
        $total = 0;
        foreach ($quantities as $index => $quantity) {
            if ($quantity === 0 && $index > 0) {
                throw new \InvalidArgumentException('A quantity is zero.');
            }
            $total += $quantity;
        }
        return $total;
    }
    /**
     * PHP turns the sum into a float once a prefix leaves the int range, which the return type refuses.
     *
     * @param list<int<0, 4000000000000000000>> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    public static function arraySumOverflows(array $amounts): int
    {
        return array_sum($amounts);
    }

    /**
     * @param list<int<0, 1000>> $amounts
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('$result <= 2000')]
    public static function arraySumExceedsTheClaimedBound(array $amounts): int
    {
        return array_sum($amounts);
    }

    /** @return 'EUR'|'USD' */
    #[Pure]
    public static function codeOutsideTheTwoCurrencies(string $code): string
    {
        return $code;
    }

    /**
     * @param int<0, 30> $x
     * @return int<0, 10>|int<20, 30>
     */
    #[Pure]
    public static function valueBetweenTheRanges(int $x): int
    {
        return $x;
    }

    /** @return lowercase-string */
    #[Pure]
    public static function anyStringAsLowercase(string $s): string
    {
        return $s;
    }

    /** @return numeric-string */
    #[Pure]
    public static function anyStringAsNumeric(string $s): string
    {
        return $s;
    }

    /** @return Suit::Hearts|Suit::Spades */
    #[Pure]
    public static function aCaseOutsideTheTwo(Suit $suit): Suit
    {
        return $suit;
    }

    /** @param 'kg'|'g'|'lbs' $unit */
    #[Ensures('$result === 1 || $result === 2')]
    public static function unitsTooWide(string $unit): int
    {
        return strlen($unit);
    }

    /** @param numeric-string $s */
    #[Ensures('$result !== "1"')]
    public static function numericStringCanBeOne(string $s): string
    {
        return $s;
    }

    /** @param lowercase-string $s */
    #[Ensures('strlen($result) < 2')]
    public static function lowercaseStringCanBeLong(string $s): string
    {
        return $s;
    }

    #[Ensures('$result === 1')]
    public static function unionIdentityIsNotAlwaysOne(int|float $x): int|float
    {
        return $x;
    }

    #[Ensures('$result === $result')]
    public static function unionNanIsNotIdenticalToItself(float|string $x): float|string
    {
        return $x;
    }

    #[Ensures('$result !== false')]
    public static function unionPositiveOrFalseCanBeFalse(int $x): int|false
    {
        if ($x > 0) {
            return $x;
        }

        return false;
    }

    #[Ensures('$result === 1')]
    public static function unionBoolMemberIsNotTheLiteralFalse(bool|int $x): int
    {
        return $x === false ? 0 : 1;
    }

    #[Ensures('$result === "one"')]
    public static function unionMatchCanTakeTheDefault(int|string $x): string
    {
        return match ($x) {
            1 => 'one',
            'a' => 'letter',
            default => 'other',
        };
    }

    /**
     * @param int<0, 5>|string $x
     * @return int<0, 3>|string
     */
    #[Pure]
    public static function unionRangeOfAMemberIsChecked(int|string $x): int|string
    {
        return $x;
    }

    /** @return non-empty-string|int */
    #[Pure]
    public static function unionStringFactIsChecked(string $x): string|int
    {
        return $x;
    }

    #[Requires('$a === 1.5')]
    #[Ensures('$result === false')]
    public static function twoUnionsShareTheirMembersAndCanBeEqual(int|float $a, float|string $b): bool
    {
        return $a === $b;
    }

    /**
     * @param int|float $x
     */
     #[Requires('!is_int($x) || ($x >= 0 && $x <= 100)')]
    #[Ensures('$result >= 0 && $result <= 100')]
    public static function narrowedToTheIntMemberButTooBig(int|float $x): int
    {
        if (!is_int($x)) {
            return 0;
        }

        return $x * 2;
    }

    #[Ensures('is_float($result)')]
    public static function theTypeOfAUnionResult(int|float $x): int|float
    {
        return $x;
    }

    #[Pure]
    public static function onlyTheIntMemberOverflows(int|float $x): int
    {
        if (is_int($x)) {
            return $x * 2;
        }

        return 0;
    }

    #[Ensures('implies($result !== false, $result >= 0)')]
    public static function theLiteralFalseIsExcludedInAContract(int $x): int|false
    {
        if ($x > -5) {
            return $x;
        }

        return false;
    }


    #[Ensures('$result === ($x === 1)')]
    public static function aFloatOneIsLooselyEqualToAnIntOne(int|float $x): bool
    {
        return $x == 1;
    }
    #[Ensures('$result === false')]
    public static function aFloatMemberCanBeNan(int|float $x): bool
    {
        return is_nan($x);
    }
    #[Ensures('$result === false')]
    public static function aStringCanBeNumeric(string $code): bool
    {
        return is_numeric($code);
    }

    #[Ensures('$result === ($mass !== null)')]
    public static function anInstanceCheckIsNotTheNullCheck(ReplayKg|ReplayLb|null $mass): bool
    {
        return $mass instanceof ReplayKg;
    }

    #[Ensures('$result instanceof ReplayLb')]
    public static function theWrongClassIsBuilt(float $value): ReplayKg|ReplayLb
    {
        return new ReplayKg($value);
    }

    #[Ensures('$result >= 0.0')]
    public static function aPropertyHoldingAUnionIsNarrowed(ReplayWeighing $weighing): float
    {
        if ($weighing->mass instanceof ReplayKg) {
            return $weighing->mass->value;
        }
        return $weighing->mass->value * 0.5;
    }

    #[Ensures('$result >= 0.0')]
    public static function aCallThatTakesAUnion(ReplayKg|ReplayLb $mass): float
    {
        return self::inKilograms($mass);
    }

    #[Ensures('$result instanceof ReplayKg')]
    public static function aCallThatReturnsAUnion(float $value): ReplayKg|ReplayLb
    {
        return self::lighter($value);
    }

    /**
     * @param array<string, int<0, 100000>> $rates
     */
    #[Ensures('$result >= 0')]
    public static function aMapReadThatMisses(array $rates, string $country): int
    {
        return $rates[$country];
    }

    /**
     * @param array<int, int<0, 100>> $byId
     */
    #[Ensures('$result >= 0')]
    public static function anIntKeyedMapReadThatMisses(array $byId, int $id): int
    {
        return $byId[$id];
    }

    /**
     * @param 'kg'|'g'|'oz' $unit
     */
    #[Ensures('$result > 0.0')]
    public static function aConstantTableReadThatMisses(string $unit): float
    {
        return self::REPLAY_FACTORS[$unit];
    }

    #[Ensures('$result >= 2.0')]
    public static function aConstantTableDefaultThatIsTooSmall(string $unit): float
    {
        return self::REPLAY_FACTORS[$unit] ?? 1.0;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Requires('array_key_exists("1", $rates)')]
    #[Ensures('$result >= 0')]
    public static function aZeroPrefixedKeyIsNotTheIntKey(array $rates): int
    {
        return $rates['01'];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('count($result) === 0')]
    public static function aMapThatIsNotEmpty(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int> $rates
     * @return array<string, int<0, 100>>
     */
    #[Pure]
    public static function aMapReturnedOutsideItsType(array $rates): array
    {
        return $rates;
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
     * @return array<string, float>
     */
    #[Pure]
    public static function anIntKeyWrittenToAStringMap(string $label, float $kilograms): array
    {
        $result = [];
        $result[$label] = $kilograms;

        return $result;
    }

    /**
     * @return array<string, float|string>
     */
    #[Pure]
    public static function aSummaryWhoseLabelIsAnIntKey(float $kilograms, string $label): array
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
     * @return array<int, string>
     */
    #[Ensures('count($result) === 3')]
    public static function anIntKeyedLiteralWithTwoKeys(): array
    {
        return [5 => 'a', -1 => 'b'];
    }

    /**
     * @param non-decimal-int-string $first
     * @param non-decimal-int-string $second
     * @return array<string, int>
     */
    #[Ensures('count($result) === 2')]
    public static function twoWritesToTheSameKey(string $first, string $second): array
    {
        $counts = [];
        $counts[$first] = 1;
        $counts[$second] = 2;

        return $counts;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @return array<string, int<0, 100>>
     */
    #[Ensures('$result !== $rates')]
    public static function aMapReturnedUnchangedClaimedDifferent(array $rates): array
    {
        return $rates;
    }

    /**
     * @param array<string, int<0, 100>> $rates
     */
    #[Ensures('$result === false')]
    public static function aMapThatIsTheLiteral(array $rates): bool
    {
        return $rates === ['kg' => 100];
    }

    /**
     * @param array<string, int<0, 100>> $rates
     * @param array<string, int<0, 100>> $other
     */
    #[Ensures('$result === false')]
    public static function twoMapsThatAreIdentical(array $rates, array $other): bool
    {
        return $rates === $other;
    }

    /**
     * @return array<string, float|string>
     */
    #[Requires('$kilograms === $kilograms')]
    #[Ensures('count($result) === 3')]
    public static function aWidenedMapOfFloatsWithTheWrongCount(float $kilograms): array
    {
        return self::unitFactors($kilograms);
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int|string>
     */
    #[Requires('array_key_exists($key, $counts)')]
    #[Ensures('is_string($result[$key])')]
    public static function aWidenedMapOfIntsThatHoldsNoString(array $counts, string $key): array
    {
        return $counts;
    }

    /**
     * @param list<int> $numbers
     * @return list<int|string>
     */
    #[Requires('count($numbers) > 0')]
    #[Ensures('is_string($result[0])')]
    public static function aWidenedListOfIntsThatHoldsNoString(array $numbers): array
    {
        return $numbers;
    }

    /**
     * @param list<int<0, 3>> $values
     * @return array<int, int>
     */
    #[Requires('count($values) <= 3')]
    #[Ensures('count($result) === count($values)')]
    public static function aMapCountedInALoopClaimedDistinct(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param non-decimal-int-string $key
     * @return array<string, int>
     */
    #[Pure]
    public static function aMapKeyIncrementedThatMayBeMissing(string $key, bool $known): array
    {
        $counts = [];
        if ($known) {
            $counts[$key] = 1;
        }
        $counts[$key]++;

        return $counts;
    }

    /**
     * @return array<string, float>
     */
    private static function unitFactors(float $kilograms): array
    {
        return ['kg' => $kilograms, 'g' => $kilograms * 1000.0];
    }

    private static function inKilograms(ReplayKg|ReplayLb $mass): float
    {
        if ($mass instanceof ReplayKg) {
            return $mass->value;
        }
        return $mass->value * 0.5;
    }

    private static function lighter(float $value): ReplayKg|ReplayLb
    {
        if ($value > 0.0) {
            return new ReplayKg($value);
        }
        return new ReplayLb($value);
    }
    private static function twice(int $x): int

    {
        return $x * 2;
    }

    #[Requires('$x >= 0')]
    private static function halve(int $x): int
    {
        return intdiv($x, 2);
    }
}

final class ReplayFactoryException extends \RuntimeException
{
    public static function forValue(int $value): self
    {
        return new self('Invalid value ' . $value);
    }
}

final readonly class ReplayKg
{
    public function __construct(public float $value)
    {
    }
}

final readonly class ReplayLb
{
    public function __construct(public float $value)
    {
    }
}

final readonly class ReplayWeighing
{
    public function __construct(public ReplayKg|ReplayLb $mass)
    {
    }
}

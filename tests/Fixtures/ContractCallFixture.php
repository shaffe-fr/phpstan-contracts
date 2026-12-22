<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * Contracts that call methods: static ones, private ones, methods of the result, of data objects and of `$this` without
 * state, and what is refused or reported in them.
 */
final class ContractCallFixture
{
    private static function double(int $x): int
    {
        return $x * 2;
    }

    #[Requires('$x >= 0')]
    private static function half(int $x): int
    {
        return intdiv($x, 2);
    }

    private static function strictlyPositive(int $x): int
    {
        if ($x <= 0) {
            throw new \InvalidArgumentException('not positive');
        }

        return $x;
    }

    /** @param list<int> $amounts */
    private static function holdsANegative(array $amounts): bool
    {
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                return true;
            }
        }

        return false;
    }

    private static function rate(bool $exact): int|float
    {
        if ($exact) {
            return 1;
        }

        return 1.5;
    }

    private function limit(): int
    {
        return 100;
    }

    /** @param int<0, 1000> $x */
    #[Ensures('$result === self::double($x)')]
    #[Ensures('self::half($result) === $x')]
    #[Ensures('static::double(x: $x) + PHP_INT_MAX > $x')]
    public static function doubles(int $x): int
    {
        return $x + $x;
    }

    /** @param int<0, 1000> $x */
    #[Ensures('$result === self::double($x)')]
    public static function doublesBroken(int $x): int
    {
        return $x + $x + 1;
    }

    #[Ensures('$result <= $this->limit()')]
    public function capped(int $x): int
    {
        return min($x, $this->limit());
    }

    #[Ensures('$result < $this->limit()')]
    public function cappedBroken(int $x): int
    {
        return min($x, 100);
    }

    /** The body of the called method overflows for some inputs, where PHP has no int to compare with. */
    #[Ensures('$result || self::double($x) !== 3')]
    public static function overflowsInTheCalledMethod(int $x): bool
    {
        return false;
    }

    /** The arithmetic of a contract is mathematical, but an argument is a PHP int. */
    #[Ensures('$x + 1 > $x')]
    #[Ensures('self::half(max(0, $x + 1)) >= 0')]
    public static function overflowsInAnArgument(int $x): int
    {
        return 1;
    }

    /** @param list<int> $amounts */
    #[Requires('count($amounts) <= 2')]
    #[Ensures('self::half(max(0, array_sum($amounts))) >= 0')]
    public static function overflowsInTheSumOfAnArgument(array $amounts): int
    {
        return 1;
    }

    #[Ensures('self::half($x) <= $x')]
    public static function violatesAPrecondition(int $x): int
    {
        return 1;
    }

    #[Ensures('implies($x >= 0, self::half($x) <= $x)')]
    #[Ensures('$x < 0 || self::half($x) >= 0')]
    public static function guardsThePrecondition(int $x): int
    {
        return 1;
    }

    /** @param int<1, 10> $x */
    #[Ensures('self::strictlyPositive($x) === $x')]
    public static function callsAMethodThatThrows(int $x): int
    {
        return 1;
    }

    #[Ensures('$result === self::recursion($x)')]
    public static function recursion(int $x): int
    {
        return $x;
    }

    /** @param list<int> $amounts */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('$result === self::holdsANegative($amounts)')]
    public static function boundedLoop(array $amounts): bool
    {
        foreach ($amounts as $amount) {
            if ($amount <= -1) {
                return true;
            }
        }

        return false;
    }

    /** @param list<int> $amounts */
    #[Requires('!self::holdsANegative($amounts)')]
    #[Ensures('$result >= 0')]
    public static function unboundedLoopInARequires(array $amounts): int
    {
        foreach ($amounts as $amount) {
            if ($amount > 5) {
                return $amount;
            }
        }

        return 0;
    }

    /** @param list<int> $amounts */
    #[Ensures('self::holdsANegative($amounts)')]
    public static function unboundedLoopInAnEnsuresBroken(array $amounts): int
    {
        foreach ($amounts as $amount) {
            if ($amount > 5) {
                return $amount;
            }
        }

        return 0;
    }

    /**
     * @param list<int<-5, 5>> $amounts
     * @return list<int>
     */
    #[Requires('count($amounts) <= 3')]
    #[Ensures('all($result, fn (int $i): bool => $result[$i] === self::double($amounts[$i]))')]
    #[Ensures('count_if($result, fn (int $i): bool => self::double($amounts[$i]) !== $result[$i]) === 0')]
    public static function overKeys(array $amounts): array
    {
        $doubled = [];
        foreach ($amounts as $amount) {
            $doubled[] = $amount * 2;
        }

        return $doubled;
    }

    #[Requires('$point->x >= 0 && $point->y >= 0 && $point->sum() === 3')]
    #[Ensures('$result->sum() === 6')]
    #[Ensures('(new Point($point->y, $point->x))->sum() === 3')]
    public static function dataObjects(Point $point): Point
    {
        return new Point($point->x, 6 - $point->x);
    }

    #[Ensures('is_int(self::rate($exact)) === $exact')]
    public static function typeOfACallResult(bool $exact): int
    {
        return 1;
    }

    #[Ensures('$stage->rank() >= 0')]
    public static function onANullable(?ContractCallStage $stage): int
    {
        return 1;
    }

    /** @return list<int> */
    private static function codes(): array
    {
        return [1, 2];
    }

    #[Ensures('$result && (in_array(1, self::codes(), true) || self::holdsANegative([$x]))')]
    public static function aCallThatPhpNeverMakes(int $x): bool
    {
        return in_array(2, self::codes(), true) || self::double($x) === 4;
    }

    #[Ensures('$result === ($x < 0)')]
    public static function aCallMadeOnlyWhenNeeded(int $x): bool
    {
        return in_array(3, self::codes(), true) || self::holdsANegative([$x]);
    }

    #[Requires('self::double($x) === 4')]
    private static function onlyTwo(int $x): int
    {
        return $x;
    }

    #[Ensures('$result === 2')]
    public static function meetsAPreconditionThatCalls(): int
    {
        return self::onlyTwo(2);
    }

    #[Ensures('$result === 3')]
    public static function breaksAPreconditionThatCalls(): int
    {
        return self::onlyTwo(3);
    }
}

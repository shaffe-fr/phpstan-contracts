<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use InvalidArgumentException;
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Throws;

/**
 * Loops over lists that nothing bounds, with a contract that is false, or that the proof of one arbitrary iteration cannot
 * reach. Each false one breaks in a way that a faulty translation of that iteration would miss.
 */
final class AnyLengthRefusedFixture
{
    /**
     * Only the empty list breaks it: assuming that the list has the arbitrary element would hide it.
     *
     * @param list<int> $amounts
     */
    #[Ensures('count($amounts) > 0 || $result === 1')]
    public static function onlyTheEmptyList(array $amounts): int
    {
        foreach ($amounts as $amount) {
            return 1;
        }

        return 0;
    }

    /**
     * Only the second iteration returns 1: an iteration that started from the values before the loop would miss it.
     *
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0')]
    public static function onlyTheSecondIteration(array $amounts): int
    {
        $seen = false;
        foreach ($amounts as $amount) {
            if ($seen) {
                return 1;
            }
            $seen = true;
        }

        return 0;
    }

    /**
     * The unrolling covers ten elements, and the twelfth breaks it.
     *
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0')]
    public static function onlyTheTwelfthIteration(array $amounts): int
    {
        $count = 0;
        foreach ($amounts as $i => $amount) {
            if ($i === 11) {
                return 1;
            }
            $count = $i;
        }

        return 0;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === false')]
    public static function onlyAfterTheLoop(array $amounts): bool
    {
        $any = false;
        foreach ($amounts as $amount) {
            $any = true;
        }

        return $any;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === false')]
    public static function onlyAfterAContinue(array $amounts): bool
    {
        $any = false;
        foreach ($amounts as $amount) {
            if ($amount > 5) {
                $any = true;
                continue;
            }
        }

        return $any;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0')]
    public static function onlyAfterABreak(array $amounts): int
    {
        $found = 0;
        foreach ($amounts as $amount) {
            if ($amount === 7) {
                $found = 2;
                break;
            }
        }

        return $found;
    }

    /**
     * The array that the `break` leaves is not the one from before the loop, and has another type.
     *
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0')]
    public static function anotherTypeAfterABreak(array $amounts): int
    {
        $out = [];
        foreach ($amounts as $amount) {
            $out = [$amount];
            break;
        }

        return count($out);
    }

    /**
     * The key keeps its last value after the loop.
     *
     * @param list<int> $amounts
     */
    #[Ensures('$result === -1')]
    public static function theKeyAfterTheLoop(array $amounts): int
    {
        $i = -1;
        foreach ($amounts as $i => $amount) {
        }

        return $i;
    }

    /**
     * The iteration that overflows ends normally, and so does not return.
     *
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0')]
    public static function overflowsWithoutReturning(array $amounts): int
    {
        foreach ($amounts as $amount) {
            $next = $amount + 1;
        }

        return 0;
    }

    /**
     * @param list<int> $amounts
     */
    private static function overflowInACallee(array $amounts): int
    {
        foreach ($amounts as $amount) {
            $next = $amount + 1;
        }

        return 0;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0')]
    public static function callsAnOverflow(array $amounts): int
    {
        return self::overflowInACallee($amounts);
    }

    /**
     * The variable written by the inner loop is carried by the outer one.
     *
     * @param list<int> $amounts
     * @param list<int> $others
     */
    #[Ensures('$result === 0')]
    public static function writtenByTheInnerLoop(array $amounts, array $others): int
    {
        $last = 0;
        foreach ($amounts as $amount) {
            if ($last === 3) {
                return 1;
            }
            foreach ($others as $other) {
                $last = 3;
            }
        }

        return 0;
    }

    /**
     * @param list<int> $amounts
     */
    #[Throws(InvalidArgumentException::class, when: 'count($amounts) > 0')]
    #[Ensures('$result === 0')]
    public static function returnsWhereItMustThrow(array $amounts): int
    {
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                throw new InvalidArgumentException('negative');
            }
        }

        return 0;
    }

    /**
     * True, but only with what the iterations before left in $total.
     *
     * @param list<int<0, 100>> $amounts
     */
    #[Ensures('$result >= 0')]
    public static function needsAnInvariant(array $amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += $amount;
        }

        return $total;
    }

    /**
     * True, but a condition on every key is expanded over the first keys only.
     *
     * @param list<int> $amounts
     */
    #[Ensures('implies($result, all($amounts, fn (int $i): bool => $amounts[$i] >= 0))')]
    public static function needsEveryKey(array $amounts): bool
    {
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                return false;
            }
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use InvalidArgumentException;
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;
use PhpstanContracts\Attribute\Throws;

/**
 * Loops over lists that nothing bounds, proven for every length: each method is replayed in PHP on longer lists than the
 * ones the unrolling covers.
 */
final class AnyLengthFixture
{
    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result >= -1 && $result < count($amounts)')]
    #[Ensures('implies(count($amounts) === 0, $result === -1)')]
    #[Ensures('implies($result >= 0, $amounts[$result] === $wanted)')]
    public static function positionOf(array $amounts, int $wanted): int
    {
        foreach ($amounts as $i => $amount) {
            if ($amount === $wanted) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * @param array<int, int> $amounts
     * @param list<int> $keys
     */
    #[Ensures('$result === null || $result < 0')]
    public static function firstNegativeByKey(array $amounts, array $keys): ?int
    {
        $byKey = [];
        foreach ($amounts as $key => $amount) {
            $byKey[$key] = $amount;
        }
        foreach ($keys as $key) {
            $amount = $byKey[$key] ?? null;
            if ($amount === null) {
                continue;
            }
            $failure = self::negative($amount);
            if ($failure !== null) {
                return $failure;
            }
        }

        return null;
    }

    private static function negative(int $amount): ?int
    {
        return $amount < 0 ? $amount : null;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === 0 || $result === 2')]
    public static function leavesWithBreak(array $amounts): int
    {
        $found = 0;
        foreach ($amounts as $amount) {
            if ($amount === 7) {
                $found = 2;
                break;
            }
        }

        return $found === 2 ? 2 : 0;
    }

    /**
     * @param list<int> $amounts
     * @param list<int> $others
     */
    #[Ensures('$result >= 0 && $result <= 2')]
    public static function leavesTwoLoops(array $amounts, array $others): int
    {
        foreach ($amounts as $amount) {
            foreach ($others as $other) {
                if ($amount === $other) {
                    break 2;
                }
                if ($other === 0) {
                    continue 2;
                }
                if ($other === 9) {
                    return 1;
                }
            }
        }

        return 2;
    }

    /**
     * @param list<int> $amounts
     */
    #[Throws(InvalidArgumentException::class)]
    #[Ensures('$result === 0')]
    public static function throwsFromTheBody(array $amounts): int
    {
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                throw new InvalidArgumentException('negative');
            }
        }

        return 0;
    }

    /**
     * @param list<int> $amounts
     */
    private static function sevenOrFive(array $amounts): int
    {
        foreach ($amounts as $amount) {
            if ($amount === 1) {
                return 7;
            }
        }

        return 5;
    }

    /**
     * @param list<int> $amounts
     */
    #[Ensures('$result === 5')]
    public static function callsALoopInACondition(array $amounts): int
    {
        if (self::sevenOrFive($amounts) > 7 || self::sevenOrFive($amounts) < 5) {
            return 1;
        }

        return 5;
    }

    /**
     * The list is an empty array before the loop, and a list of ints in it.
     *
     * @param list<int> $amounts
     * @return list<int>
     */
    #[Ensures('implies(count($amounts) === 0, count($result) === 0)')]
    public static function buildsAList(array $amounts): array
    {
        $out = [];
        foreach ($amounts as $amount) {
            if ($amount > 0) {
                $out[] = $amount;
            }
        }

        return $out;
    }

    /**
     * The bounded list is unrolled, the other one is not.
     *
     * @param list<int> $few
     * @param list<int> $many
     */
    #[Requires('count($few) <= 3')]
    #[Ensures('$result >= 0 && $result <= 3')]
    public static function boundedAndUnbounded(array $few, array $many): int
    {
        foreach ($many as $amount) {
            if ($amount === 0) {
                return 0;
            }
        }
        $count = 0;
        foreach ($few as $amount) {
            $count += 1;
        }

        return $count;
    }
}

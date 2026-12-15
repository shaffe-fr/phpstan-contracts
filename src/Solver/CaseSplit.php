<?php

declare(strict_types=1);

namespace PhpstanContracts\Solver;

/**
 * Builds the cases of a split of a check by the length of one list.
 *
 * The cases are a partition of every possible length: each of 0 to `$bound`, and one for the
 * lengths outside them. A bound with more lengths than a split has cases keeps one case for each
 * of the shortest lengths, and one for all the lengths from the next one to the bound. A length is
 * an integer, so every model of the check satisfies exactly one case. That is what makes the
 * answers combine: the check is unsatisfiable when every case is, and a model of one case is a
 * model of the check.
 */
final class CaseSplit
{
    /** The most cases a split may have, the one for the lengths outside the bound included. */
    public const MAXIMUM_CASES = 12;

    /**
     * @param string $length the SMT term of the length of the list, such as `(List_Int_len l@1)`
     * @return list<SplitCase>|null null for a negative bound, which no list has
     */
    public static function cases(string $length, int $bound): ?array
    {
        if ($bound < 0) {
            return null;
        }

        // One case per length when they all fit; otherwise the last case before the one outside
        // the bound holds every length from `$shared` to the bound.
        $shared = $bound + 2 > self::MAXIMUM_CASES ? self::MAXIMUM_CASES - 2 : null;
        $cases = [];
        for ($size = 0; $size <= ($shared === null ? $bound : $shared - 1); ++$size) {
            $cases[] = new SplitCase($size, sprintf('(assert (= %s %d))', $length, $size), (string) $size);
        }
        if ($shared !== null) {
            $cases[] = new SplitCase(null, sprintf('(assert (and (>= %1$s %2$d) (<= %1$s %3$d)))', $length, $shared, $bound), sprintf('%d..%d', $shared, $bound));
        }
        $cases[] = new SplitCase(null, sprintf('(assert (or (< %1$s 0) (> %1$s %2$d)))', $length, $bound), sprintf('outside 0..%d', $bound));

        return $cases;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * What {@see IntervalProver} knows at one point of a method, by the SMT text of each term: the
 * bounds of the integers, the integers a term cannot be, and the formulas that hold or do not.
 *
 * A bound that is missing is not known, which is always allowed: every fact is only ever added.
 */
final class IntervalFacts
{
    /** @var array<string, int> */
    public array $lower = [];

    /** @var array<string, int> */
    public array $upper = [];

    /** @var array<string, array<int, true>> */
    public array $distinct = [];

    /** @var array<string, bool> */
    public array $known = [];

    /** @var array<string, array{int|null, int|null}> the intervals computed from these facts, emptied when a bound is added */
    public array $computed = [];

    public function atLeast(string $term, int $bound): void
    {
        if (!isset($this->lower[$term]) || $this->lower[$term] < $bound) {
            $this->lower[$term] = $bound;
            $this->computed = [];
        }
    }

    public function atMost(string $term, int $bound): void
    {
        if (!isset($this->upper[$term]) || $this->upper[$term] > $bound) {
            $this->upper[$term] = $bound;
            $this->computed = [];
        }
    }

    public function not(string $term, int $value): void
    {
        $this->distinct[$term][$value] = true;
        $this->computed = [];
    }

    /**
     * The same facts, to which those of a path can be added without changing these.
     */
    public function branch(): self
    {
        $branch = clone $this;
        $branch->computed = [];

        return $branch;
    }

    /**
     * @param array{int|null, int|null} $interval
     * @return array{int|null, int|null} the part of the interval that the facts about the term allow
     */
    public function narrow(string $term, array $interval): array
    {
        [$lower, $upper] = $interval;
        $known = $this->lower[$term] ?? null;
        if ($known !== null && ($lower === null || $known > $lower)) {
            $lower = $known;
        }
        $known = $this->upper[$term] ?? null;
        if ($known !== null && ($upper === null || $known < $upper)) {
            $upper = $known;
        }
        $excluded = $this->distinct[$term] ?? [];
        if ($excluded !== []) {
            while ($lower !== null && isset($excluded[$lower]) && $lower < PHP_INT_MAX) {
                ++$lower;
            }
            while ($upper !== null && isset($excluded[$upper]) && $upper > PHP_INT_MIN) {
                --$upper;
            }
        }

        return [$lower, $upper];
    }
}

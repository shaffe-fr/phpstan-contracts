<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\SExpr;

/**
 * Proves the obligations that bounds alone settle, such as `$i + 1` with `$i` in `int<0, 100>`, so that
 * Z3 is not asked for them.
 *
 * It reads the same SMT terms that Z3 gets, over the mathematical integers, and only uses what the
 * script asserts before the check: the definitions, the domains of the inputs and the `#[Requires]`,
 * and the path condition of the obligation itself. An obligation it proves is therefore one that Z3 could
 * only answer `unsat`, and the assumption that would follow it already follows from the script: leaving it
 * out changes no other answer.
 *
 * It can only prove, never refute. A bound that does not fit in a PHP int, an operation it does not know,
 * a term too long or a path too deep is "not known", and the obligation goes to Z3 as before.
 *
 * @phpstan-type Expression string|list<mixed>
 * @phpstan-type Interval array{int|null, int|null}
 */
final class IntervalProver
{
    private const UNKNOWN = [null, null];

    /** A longer term is not read: it is not worth the time, and Z3 decides it. */
    private const MAX_LENGTH = 4_000;

    /** The terms read for one obligation, which bounds its cost on a deep or branching path. */
    private const MAX_STEPS = 1_500;

    /** Far below the nesting limit that Xdebug sets by default. */
    private const MAX_DEPTH = 120;

    private IntervalFacts $facts;

    /** @var array<string, string> the value of each defined symbol */
    private array $definitions = [];

    /** @var array<string, Expression|null> */
    private array $parsed = [];

    /** @var array<string, array{int, int}> the bounds of the elements of an input list, by the SMT text of the list */
    private array $elements = [];

    private int $steps = 0;

    public function __construct()
    {
        $this->facts = new IntervalFacts();
    }

    /**
     * The script declares the symbol and asserts that it equals the value.
     */
    public function define(string $symbol, string $value): void
    {
        if (strlen($value) <= self::MAX_LENGTH) {
            $this->definitions[$symbol] = $value;
        }
    }

    /**
     * The script asserts the formula, whatever the path.
     */
    public function assume(string $formula): void
    {
        $this->steps = 0;
        $expression = $this->parse($formula);
        if ($expression !== null) {
            $this->learn($expression, true, $this->facts, 0);
        }
    }

    /**
     * The script asserts that every element of the list, at a key below its length, is within the bounds.
     */
    public function boundElements(string $list, int $min, int $max): void
    {
        $this->elements[$list] = [$min, $max];
    }

    /**
     * Whether the goal holds wherever the path condition does. False only means that it is not known.
     */
    public function proves(string $pathCondition, string $goal): bool
    {
        $claim = $this->parse($goal);
        if ($claim === null) {
            return false;
        }

        $this->steps = 0;
        if ($this->holds($claim, true, $this->facts, 0)) {
            return true;
        }
        if ($pathCondition === 'true') {
            return false;
        }
        $path = $this->parse($pathCondition);
        if ($path === null) {
            return false;
        }

        $this->steps = 0;
        $facts = $this->facts->branch();
        $this->learn($path, true, $facts, 0);

        return $this->holds($claim, true, $facts, 0);
    }

    /**
     * Adds what follows from a formula that holds (`$positive`) or does not.
     *
     * @param Expression $formula
     */
    private function learn(string|array $formula, bool $positive, IntervalFacts $facts, int $depth): void
    {
        if (++$this->steps > self::MAX_STEPS || $depth > self::MAX_DEPTH) {
            return;
        }
        $operator = is_array($formula) ? ($formula[0] ?? null) : null;
        if (is_array($formula) && $operator === 'not' && count($formula) === 2) {
            $this->learn(self::expression($formula[1]), !$positive, $facts, $depth + 1);
            return;
        }

        $text = SExpr::render($formula);
        if (isset($facts->known[$text])) {
            return;
        }
        $facts->known[$text] = $positive;
        if (is_string($formula)) {
            $definition = $this->definitionOf($formula);
            if ($definition !== null) {
                $this->learn($definition, $positive, $facts, $depth + 1);
            }
            return;
        }

        if ($operator === ($positive ? 'and' : 'or')) {
            foreach (array_slice($formula, 1) as $part) {
                $this->learn(self::expression($part), $positive, $facts, $depth + 1);
            }
            return;
        }
        if (count($formula) === 3 && in_array($operator, ['<', '<=', '>', '>=', '='], true)) {
            $this->learnComparison($operator, self::expression($formula[1]), self::expression($formula[2]), $positive, $facts, $depth + 1);
        }
    }

    /**
     * @param '<'|'<='|'>'|'>='|'=' $operator
     * @param Expression $left
     * @param Expression $right
     */
    private function learnComparison(string $operator, string|array $left, string|array $right, bool $positive, IntervalFacts $facts, int $depth): void
    {
        if ($operator === '=') {
            if ($positive) {
                $this->learnAtMost($left, $right, false, $facts, $depth);
                $this->learnAtMost($right, $left, false, $facts, $depth);
                return;
            }
            foreach ([[$left, $right], [$right, $left]] as [$term, $other]) {
                [$lower, $upper] = $this->interval($other, $facts, $depth);
                if ($lower !== null && $lower === $upper) {
                    $facts->not(SExpr::render($term), $lower);
                }
            }
            return;
        }

        $isLess = $operator === '<' || $operator === '<=';
        $isStrict = $operator === '<' || $operator === '>';
        if (!$positive) {
            // not (a < b) is b <= a.
            $isLess = !$isLess;
            $isStrict = !$isStrict;
        }
        $this->learnAtMost($isLess ? $left : $right, $isLess ? $right : $left, $isStrict, $facts, $depth);
    }

    /**
     * `$small <= $large`, or `$small < $large`.
     *
     * @param Expression $small
     * @param Expression $large
     */
    private function learnAtMost(string|array $small, string|array $large, bool $strict, IntervalFacts $facts, int $depth): void
    {
        $lower = $this->interval($small, $facts, $depth)[0];
        $upper = $this->interval($large, $facts, $depth)[1];
        $gap = $strict ? 1 : 0;
        if ($upper !== null && $upper >= PHP_INT_MIN + $gap) {
            $facts->atMost(SExpr::render($small), $upper - $gap);
        }
        if ($lower !== null && $lower <= PHP_INT_MAX - $gap) {
            $facts->atLeast(SExpr::render($large), $lower + $gap);
        }
    }

    /**
     * Whether the facts settle that the formula holds (`$positive`), or that it does not.
     *
     * @param Expression $formula
     */
    private function holds(string|array $formula, bool $positive, IntervalFacts $facts, int $depth): bool
    {
        if (++$this->steps > self::MAX_STEPS || $depth > self::MAX_DEPTH) {
            return false;
        }
        if ($formula === 'true' || $formula === 'false') {
            return $positive === ($formula === 'true');
        }
        if (($facts->known[SExpr::render($formula)] ?? null) === $positive) {
            return true;
        }
        if (is_string($formula)) {
            $definition = $this->definitionOf($formula);

            return $definition !== null && $this->holds($definition, $positive, $facts, $depth + 1);
        }

        $operator = $formula[0] ?? null;
        if ($operator === 'not' && count($formula) === 2) {
            return $this->holds(self::expression($formula[1]), !$positive, $facts, $depth + 1);
        }
        if ($operator === 'and' || $operator === 'or') {
            $needsAll = ($operator === 'and') === $positive;
            foreach (array_slice($formula, 1) as $part) {
                if ($this->holds(self::expression($part), $positive, $facts, $depth + 1) !== $needsAll) {
                    return !$needsAll;
                }
            }

            return $needsAll;
        }
        if (count($formula) !== 3 || !in_array($operator, ['<', '<=', '>', '>=', '='], true)) {
            return false;
        }

        [$leftLower, $leftUpper] = $this->interval(self::expression($formula[1]), $facts, $depth + 1);
        [$rightLower, $rightUpper] = $this->interval(self::expression($formula[2]), $facts, $depth + 1);
        if ($operator === '=') {
            return $positive
                ? $leftLower !== null && $leftLower === $leftUpper && $leftLower === $rightLower && $leftLower === $rightUpper
                : self::isBelow($leftUpper, $rightLower, true) || self::isBelow($rightUpper, $leftLower, true);
        }

        $isLess = $operator === '<' || $operator === '<=';
        $isStrict = $operator === '<' || $operator === '>';
        if (!$positive) {
            $isLess = !$isLess;
            $isStrict = !$isStrict;
        }

        return $isLess ? self::isBelow($leftUpper, $rightLower, $isStrict) : self::isBelow($rightUpper, $leftLower, $isStrict);
    }

    private static function isBelow(?int $upper, ?int $lower, bool $strict): bool
    {
        return $upper !== null && $lower !== null && ($strict ? $upper < $lower : $upper <= $lower);
    }

    /**
     * Bounds of the value of a term wherever the facts hold. A term that is not an int has none.
     *
     * @param Expression $term
     * @return Interval
     */
    private function interval(string|array $term, IntervalFacts $facts, int $depth): array
    {
        $literal = self::literal($term);
        if ($literal !== null) {
            return [$literal, $literal];
        }
        if (++$this->steps > self::MAX_STEPS || $depth > self::MAX_DEPTH) {
            return self::UNKNOWN;
        }

        $text = SExpr::render($term);
        if (isset($facts->computed[$text])) {
            return $facts->computed[$text];
        }
        if (is_string($term)) {
            $definition = $this->definitionOf($term);
            $interval = $definition === null ? self::UNKNOWN : $this->interval($definition, $facts, $depth + 1);
        } else {
            $interval = $this->operation($term, $facts, $depth + 1);
        }

        $interval = $facts->narrow($text, $interval);
        if ($this->withinBudget()) {
            // What is computed after the limit is missing bounds that another obligation can find.
            $facts->computed[$text] = $interval;
        }

        return $interval;
    }

    private function withinBudget(): bool
    {
        return $this->steps <= self::MAX_STEPS;
    }

    /**
     * @param list<mixed> $term
     * @return Interval
     */
    private function operation(array $term, IntervalFacts $facts, int $depth): array
    {
        $operator = $term[0] ?? null;
        $count = count($term);
        if ($operator === 'ite' && $count === 4) {
            return $this->choice(self::expression($term[1]), self::expression($term[2]), self::expression($term[3]), $facts, $depth);
        }
        if ($operator === 'str.len') {
            return [0, null];
        }
        if ($operator === 'select' && $count === 3) {
            return $this->element(self::expression($term[1]), self::expression($term[2]), $facts, $depth);
        }
        if ($operator === '-' && $count === 2) {
            [$lower, $upper] = $this->interval(self::expression($term[1]), $facts, $depth);

            return [self::int($upper === null ? null : -$upper), self::int($lower === null ? null : -$lower)];
        }
        if ($count !== 3 || !in_array($operator, ['+', '-', '*', 'php_mod', 'php_intdiv'], true)) {
            return self::UNKNOWN;
        }

        $left = $this->interval(self::expression($term[1]), $facts, $depth);
        $right = $this->interval(self::expression($term[2]), $facts, $depth);

        return match ($operator) {
            '+' => [self::sum($left[0], $right[0]), self::sum($left[1], $right[1])],
            '-' => [self::difference($left[0], $right[1]), self::difference($left[1], $right[0])],
            '*' => self::product($left, $right),
            'php_mod' => self::modulo($left, $right),
            'php_intdiv' => self::quotient($left, $right),
        };
    }

    /**
     * `(ite c a b)`: each value is read under the condition that selects it, which is what bounds
     * `min()`, `max()`, `abs()` and the variables assigned in a branch.
     *
     * @param Expression $condition
     * @param Expression $then
     * @param Expression $else
     * @return Interval
     */
    private function choice(string|array $condition, string|array $then, string|array $else, IntervalFacts $facts, int $depth): array
    {
        if ($this->holds($condition, true, $facts, $depth)) {
            return $this->interval($then, $facts, $depth);
        }
        if ($this->holds($condition, false, $facts, $depth)) {
            return $this->interval($else, $facts, $depth);
        }

        $whenTrue = $facts->branch();
        $this->learn($condition, true, $whenTrue, $depth);
        [$thenLower, $thenUpper] = $this->interval($then, $whenTrue, $depth);
        $whenFalse = $facts->branch();
        $this->learn($condition, false, $whenFalse, $depth);
        [$elseLower, $elseUpper] = $this->interval($else, $whenFalse, $depth);

        return [
            $thenLower === null || $elseLower === null ? null : min($thenLower, $elseLower),
            $thenUpper === null || $elseUpper === null ? null : max($thenUpper, $elseUpper),
        ];
    }

    /**
     * `(select (S_items list) key)`, an element of an input list of bounded ints. Beyond the length of
     * the list the cell holds anything, so the key must be known to be below it.
     *
     * @param Expression $items
     * @param Expression $key
     * @return Interval
     */
    private function element(string|array $items, string|array $key, IntervalFacts $facts, int $depth): array
    {
        if (!is_array($items) || count($items) !== 2 || !is_string($items[0]) || !str_ends_with($items[0], '_items')) {
            return self::UNKNOWN;
        }
        $list = self::expression($items[1]);
        $source = $list;
        while (is_string($source) && !isset($this->elements[$source]) && ($definition = $this->definitionOf($source)) !== null) {
            $source = $definition;
        }
        $bounds = $this->elements[SExpr::render($source)] ?? null;
        if ($bounds === null) {
            return self::UNKNOWN;
        }

        [$first, $last] = $this->interval($key, $facts, $depth);
        $length = $this->interval([substr($items[0], 0, -strlen('items')) . 'len', $list], $facts, $depth)[0];

        return $first !== null && $first >= 0 && self::isBelow($last, $length, true) ? $bounds : self::UNKNOWN;
    }

    /**
     * @param Interval $left
     * @param Interval $right
     * @return Interval
     */
    private static function product(array $left, array $right): array
    {
        if ($left[0] === null || $left[1] === null || $right[0] === null || $right[1] === null) {
            return $left[0] !== null && $right[0] !== null && $left[0] >= 0 && $right[0] >= 0
                ? [self::int($left[0] * $right[0]), null]
                : self::UNKNOWN;
        }

        // The extremes of a product of intervals are at their ends. One that PHP turns into a float is
        // outside the int range, on the side of its sign.
        $ends = [];
        $below = $above = false;
        foreach ([$left[0], $left[1]] as $a) {
            foreach ([$right[0], $right[1]] as $b) {
                $product = self::int($a * $b);
                if ($product !== null) {
                    $ends[] = $product;
                } elseif (($a < 0) === ($b < 0)) {
                    $above = true;
                } else {
                    $below = true;
                }
            }
        }

        return $ends === [] ? self::UNKNOWN : [$below ? null : min($ends), $above ? null : max($ends)];
    }

    /**
     * The remainder has the sign of the dividend, is not larger, and is smaller than the divisor. By
     * zero it is not defined in SMT-LIB, so it can be anything.
     *
     * @param Interval $dividend
     * @param Interval $divisor
     * @return Interval
     */
    private static function modulo(array $dividend, array $divisor): array
    {
        if ($divisor[0] === null || $divisor[1] === null || !self::hasOneSign($divisor[0], $divisor[1])) {
            return self::UNKNOWN;
        }

        // |divisor| - 1, which fits in an int for PHP_INT_MIN too.
        $largest = $divisor[0] > 0 ? $divisor[1] - 1 : -($divisor[0] + 1);

        return [
            $dividend[0] === null ? -$largest : ($dividend[0] >= 0 ? 0 : max($dividend[0], -$largest)),
            $dividend[1] === null ? $largest : ($dividend[1] <= 0 ? 0 : min($dividend[1], $largest)),
        ];
    }

    /**
     * The quotient truncated towards zero, which is monotonic in each operand while the divisor keeps
     * its sign, so its extremes are at the ends. Also handles a half-bounded divisor (`>= d` with
     * `d >= 1`, or `<= d` with `d <= -1`), where the quotient shrinks towards zero as `|divisor|` grows.
     *
     * @param Interval $dividend
     * @param Interval $divisor
     * @return Interval
     */
    private static function quotient(array $dividend, array $divisor): array
    {
        if ($dividend[0] === null || $dividend[1] === null) {
            return self::UNKNOWN;
        }
        [$aLo, $aHi] = $dividend;
        [$dLo, $dHi] = $divisor;

        if ($dLo !== null && $dHi !== null) {
            if (
                !self::hasOneSign($dLo, $dHi)
                // PHP_INT_MIN / -1 leaves the int range. An empty interval is that of a path that is never taken.
                || ($dHi === -1 && ($aLo === PHP_INT_MIN || $aHi === PHP_INT_MIN))
            ) {
                return self::UNKNOWN;
            }

            $ends = [];
            foreach ([$aLo, $aHi] as $a) {
                foreach ([$dLo, $dHi] as $b) {
                    $ends[] = intdiv($a, $b);
                }
            }

            return [min($ends), max($ends)];
        }

        if ($dLo !== null && $dLo >= 1) {
            return [
                $aLo < 0 ? intdiv($aLo, $dLo) : 0,
                $aHi > 0 ? intdiv($aHi, $dLo) : 0,
            ];
        }

        if ($dHi !== null && $dHi <= -1 && ($dHi !== -1 || ($aLo !== PHP_INT_MIN && $aHi !== PHP_INT_MIN))) {
            return [
                $aHi > 0 ? intdiv($aHi, $dHi) : 0,
                $aLo < 0 ? intdiv($aLo, $dHi) : 0,
            ];
        }

        return self::UNKNOWN;
    }

    /**
     * Whether the interval is not empty and leaves zero out.
     */
    private static function hasOneSign(int $lower, int $upper): bool
    {
        return $lower <= $upper && ($lower > 0 || $upper < 0);
    }

    private static function sum(?int $left, ?int $right): ?int
    {
        return $left === null || $right === null ? null : self::int($left + $right);
    }

    private static function difference(?int $left, ?int $right): ?int
    {
        return $left === null || $right === null ? null : self::int($left - $right);
    }

    /**
     * A bound that left the int range is not known.
     */
    private static function int(int|float|null $bound): ?int
    {
        return is_int($bound) ? $bound : null;
    }

    /**
     * The value of an integer literal: `12` or `(- 12)`.
     *
     * @param Expression $term
     */
    private static function literal(string|array $term): ?int
    {
        $negative = is_array($term) && count($term) === 2 && $term[0] === '-';
        $digits = $negative ? $term[1] : $term;
        if (!is_string($digits) || !ctype_digit($digits)) {
            return null;
        }
        $text = ($negative && $digits !== '0' ? '-' : '') . $digits;
        $value = (int) $text;

        return (string) $value === $text ? $value : null;
    }

    /**
     * @return Expression|null
     */
    private function definitionOf(string $symbol): string|array|null
    {
        $definition = $this->definitions[$symbol] ?? null;
        if ($definition === null) {
            return null;
        }
        if (!array_key_exists($symbol, $this->parsed)) {
            $this->parsed[$symbol] = $this->parse($definition);
        }

        return $this->parsed[$symbol];
    }

    /**
     * @return Expression|null
     */
    private function parse(string $term): string|array|null
    {
        if (strlen($term) > self::MAX_LENGTH) {
            return null;
        }
        $expressions = SExpr::parse($term);

        return count($expressions) === 1 ? $expressions[0] : null;
    }

    /**
     * @return Expression
     */
    private static function expression(mixed $part): string|array
    {
        /** @var Expression */
        return is_string($part) || is_array($part) ? $part : '';
    }
}

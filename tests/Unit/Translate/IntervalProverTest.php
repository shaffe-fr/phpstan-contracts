<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\IntervalProver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the bounds settle, and above all what they must leave to Z3: a wrong "settled" would hide a bug.
 * {@see \PhpstanContracts\Tests\Solver\IntervalProverSoundnessTest} compares it with Z3 on random methods.
 */
final class IntervalProverTest extends TestCase
{
    private const INT = '(and (>= %1$s (- 9223372036854775808)) (<= %1$s 9223372036854775807))';

    private IntervalProver $prover;

    protected function setUp(): void
    {
        $this->prover = new IntervalProver();
        foreach (['a', 'b'] as $int) {
            $this->prover->assume(sprintf(self::INT, $int));
        }
        $this->prover->assume('(and (>= small 0) (<= small 100))');
        $this->prover->assume('(and (>= signed (- 7)) (<= signed 5))');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function values(): iterable
    {
        yield 'a bounded int plus a literal' => ['(+ small 1)', true];
        yield 'an int plus one' => ['(+ a 1)', false];
        yield 'an int minus one' => ['(- a 1)', false];
        yield 'an int plus zero' => ['(+ a 0)', true];
        yield 'the opposite of an int, which PHP_INT_MIN does not have' => ['(- a)', false];
        yield 'the opposite of a bounded int' => ['(- signed)', true];
        yield 'a product that fits' => ['(* small 92233720368547758)', true];
        yield 'a product one step too large' => ['(* small 92233720368547759)', false];
        yield 'a product of bounded ints of both signs' => ['(* signed small)', true];
        yield 'a product with an int' => ['(* small a)', false];
        yield 'a product by minus one' => ['(* a (- 1))', false];
        yield 'a remainder by a literal' => ['(php_mod a 10)', true];
        yield 'a remainder by an int that can be zero, which SMT-LIB does not define' => ['(php_mod small b)', false];
        yield 'a quotient by a literal' => ['(php_intdiv a 2)', true];
        yield 'PHP_INT_MIN by minus one' => ['(php_intdiv a (- 1))', false];
        yield 'a quotient by an int that can be zero' => ['(php_intdiv small b)', false];
        yield 'the absolute value of an int' => ['(ite (>= a 0) a (- a))', false];
        yield 'the absolute value of a bounded int' => ['(ite (>= signed 0) signed (- signed))', true];
        yield 'the smaller of an int and a bounded one, plus one' => ['(+ (ite (<= a small) a small) 1)', true];
        yield 'the larger of an int and a bounded one, plus one' => ['(+ (ite (>= a small) a small) 1)', false];
        yield 'a literal outside the int range' => ['(+ 9223372036854775808 0)', false];
        yield 'a term that is not known' => ['(sum_List_Int x small)', false];
        yield 'a symbol that is not known' => ['c', false];
    }

    #[DataProvider('values')]
    public function testAValueIsInTheIntRange(string $value, bool $settled): void
    {
        $this->prover->define('t', $value);

        self::assertSame($settled, $this->prover->proves('true', sprintf(self::INT, 't')));
    }

    public function testThePathGivesTheBoundsThatADomainDoesNot(): void
    {
        $this->prover->define('t', '(+ a 1)');
        $this->prover->define('cond', '(< a b)');
        $this->prover->define('path', '(and cond (not (= b 0)))');

        self::assertTrue($this->prover->proves('path', sprintf(self::INT, 't')), 'a < b leaves room for one more');
        self::assertTrue($this->prover->proves('path', '(not (= b 0))'), 'the guard is the goal');
        self::assertFalse($this->prover->proves('true', sprintf(self::INT, 't')), 'what a path says does not leave it');
        self::assertFalse($this->prover->proves('(not path)', '(not (= b 0))'), 'one of the two conditions fails, not a given one');
        self::assertFalse($this->prover->proves('(or cond (> a 5))', sprintf(self::INT, 't')));
    }

    public function testQuotientWithHalfBoundedDivisorIsBounded(): void
    {
        // Mimics `$part = intdiv($totalDiscount * $lineTotal, array_sum($lineTotals))` where only `array_sum >= 1` is known.
        $this->prover->assume('(>= total 1)');
        $this->prover->assume('(and (>= price 0) (<= price 10000000))');
        $this->prover->assume('(and (>= qty 0) (<= qty 10000000))');
        $this->prover->define('prod', '(* price qty)');
        $this->prover->define('part', '(php_intdiv prod total)');
        $this->prover->define('acc', '(+ part part)');

        self::assertTrue($this->prover->proves('true', sprintf(self::INT, 'part')));
        self::assertTrue($this->prover->proves('true', sprintf(self::INT, 'acc')));
        self::assertTrue($this->prover->proves('true', '(>= part 0)'));
        self::assertTrue($this->prover->proves('true', '(<= part 100000000000000)'));

        // Half-bounded negative divisor (`<= -2`): signed dividend stays bounded too.
        $this->prover->assume('(<= negdiv (- 2))');
        $this->prover->define('negq', '(php_intdiv signed negdiv)');
        self::assertTrue($this->prover->proves('true', '(and (>= negq (- 2)) (<= negq 3))'));

        // Half-bounded `<= -1` with PHP_INT_MIN dividend must NOT be proven to fit in int.
        $this->prover->assume('(<= negone (- 1))');
        $this->prover->define('danger', '(php_intdiv a negone)');
        self::assertFalse($this->prover->proves('true', sprintf(self::INT, 'danger')));

        // Unordered distinct exclusions tighten the lower bound regardless of insertion order.
        $this->prover->assume('(>= step 0)');
        $this->prover->assume('(not (= step 1))');
        $this->prover->assume('(not (= step 0))');
        self::assertTrue($this->prover->proves('true', '(>= step 2)'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function guards(): iterable
    {
        yield 'positive' => ['(> b 0)', true];
        yield 'at least zero' => ['(>= b 0)', false];
        yield 'at least zero, and not zero' => ['(and (>= b 0) (not (= b 0)))', true];
        yield 'negative' => ['(not (>= b 0))', true];
        yield 'equal to a literal' => ['(= b 3)', true];
        yield 'greater than a bounded int' => ['(> b small)', true];
        yield 'greater than an int that can be negative' => ['(> b signed)', false];
        yield 'not another literal' => ['(not (= b 1))', false];
    }

    #[DataProvider('guards')]
    public function testADivisorThatAGuardKeepsFromZero(string $guard, bool $settled): void
    {
        self::assertSame($settled, $this->prover->proves($guard, '(not (= b 0))'));

        $this->prover->assume($guard);
        self::assertSame($settled, $this->prover->proves('true', '(not (= b 0))'), 'as a precondition');
    }

    public function testAnElementIsBoundedOnlyWhereItsKeyExists(): void
    {
        $this->prover->assume('(and (>= (L_len l) 0) (<= (L_len l) 1073741824))');
        $this->prover->boundElements('l', 0, 100);
        $this->prover->define('iter', 'l');
        $this->prover->define('elem', '(select (L_items l) 2)');
        $this->prover->define('t', '(+ elem 1)');
        $inRange = sprintf(self::INT, 't');

        self::assertFalse($this->prover->proves('true', $inRange), 'the cell of a key that does not exist holds anything');
        self::assertFalse($this->prover->proves('(< 1 (L_len l))', $inRange));
        self::assertTrue($this->prover->proves('(< 2 (L_len l))', $inRange));
        self::assertTrue($this->prover->proves('(< 2 (L_len l))', '(and (<= 0 2) (< 2 (L_len l)))'), 'the key exists');
        self::assertFalse($this->prover->proves('(< 2 (L_len l))', '(and (<= 0 3) (< 3 (L_len l)))'), 'the next one may not');
        $this->prover->define('before', '(select (L_items l) (- 1))');
        self::assertFalse($this->prover->proves('(< 2 (L_len l))', sprintf(self::INT, '(+ before 1)')));
    }

    public function testTheIntsOfMapsAndUnionsAreNotBoundedWithoutWhatTheirDomainStates(): void
    {
        // A map value is bounded only at a key that is present, and its accessor is not a list's.
        $this->prover->assume('(and (>= (M_len m) 0) (<= (M_len m) 1073741824))');
        $this->prover->boundElements('m', 0, 100);
        $this->prover->define('val', '(select (M_vals m) 0)');
        self::assertFalse($this->prover->proves('(< 0 (M_len m))', sprintf(self::INT, '(+ val 1)')), 'key 0 can be missing from a map of length 1');
        $this->prover->define('key', '(select (M_keys m) 0)');
        self::assertFalse($this->prover->proves('(< 0 (M_len m))', sprintf(self::INT, '(+ key 1)')));

        // An int in one of two ranges has no bound of either range.
        $this->prover->assume('(or (and (>= alt 0) (<= alt 10)) (and (>= alt 20) (<= alt 30)))');
        self::assertFalse($this->prover->proves('true', '(<= alt 10)'));
        self::assertFalse($this->prover->proves('true', '(>= alt 20)'));

        // The payload of a union member is in its range only where the tester holds.
        $this->prover->assume('(or (not ((_ is U_int u) u)) (and (>= (U_int_v u) 0) (<= (U_int_v u) 10)))');
        self::assertFalse($this->prover->proves('true', '(<= (U_int_v u) 10)'));
        self::assertFalse($this->prover->proves('((_ is U_int u) u)', sprintf(self::INT, '(+ (U_int_v u) 1)')), 'a tester is an atom, not a bound');
    }

    public function testASumOverAnUnrolledLoopStaysBounded(): void
    {
        $this->prover->assume('(and (>= (L_len l) 0) (<= (L_len l) 1073741824))');
        $this->prover->boundElements('l', 0, 1000);
        $path = 'true';
        $sum = '0';
        for ($k = 0; $k < 20; ++$k) {
            $this->prover->define('more' . $k, sprintf('(< %d (L_len l))', $k));
            $this->prover->define('pc' . $k, sprintf('(and %s more%d)', $path, $k));
            $this->prover->define('sum' . $k, sprintf('(+ %s (select (L_items l) %d))', $sum, $k));
            [$path, $sum] = ['pc' . $k, 'sum' . $k];

            self::assertTrue($this->prover->proves($path, sprintf(self::INT, $sum)), 'iteration ' . $k);
        }
        self::assertTrue($this->prover->proves($path, '(<= sum19 20000)'));
        self::assertFalse($this->prover->proves($path, '(<= sum19 19999)'));
    }

    public function testATermTooLongOrAPathTooDeepIsNotKnown(): void
    {
        $this->prover->define('long', '(+ small ' . str_repeat('1', 5000) . ')');
        self::assertFalse($this->prover->proves('true', sprintf(self::INT, 'long')));

        $this->prover->define('d0', 'small');
        for ($depth = 1; $depth <= 3000; ++$depth) {
            $this->prover->define('d' . $depth, '(- d' . ($depth - 1) . ' 0)');
        }
        self::assertFalse($this->prover->proves('true', sprintf(self::INT, 'd3000')), 'it stops, and does not exhaust the stack');
        self::assertTrue($this->prover->proves('true', sprintf(self::INT, 'd30')));
    }

    public function testEveryOperationContainsWhatPhpComputes(): void
    {
        $bounds = [PHP_INT_MIN, PHP_INT_MIN + 1, -8, -3, -1, 0, 1, 2, 7, PHP_INT_MAX - 1, PHP_INT_MAX];
        $operations = [
            '+' => static fn (int $a, int $b) => $a + $b,
            '-' => static fn (int $a, int $b) => $a - $b,
            '*' => static fn (int $a, int $b) => $a * $b,
            'php_mod' => static fn (int $a, int $b) => $b === 0 ? null : $a % $b,
            'php_intdiv' => static fn (int $a, int $b) => $b === 0 ? null : ($a === PHP_INT_MIN && $b === -1 ? 2.0 ** 63 : intdiv($a, $b)),
        ];
        $literal = static fn (int $value): string => $value < 0 ? '(- ' . ltrim((string) $value, '-') . ')' : (string) $value;

        $settled = 0;
        foreach ($bounds as $i => $aMin) {
            foreach (array_slice($bounds, $i, 4) as $aMax) {
                foreach ($bounds as $j => $bMin) {
                    foreach (array_slice($bounds, $j, 4) as $bMax) {
                        $prover = new IntervalProver();
                        $prover->assume(sprintf('(and (>= x %s) (<= x %s))', $literal($aMin), $literal($aMax)));
                        $prover->assume(sprintf('(and (>= y %s) (<= y %s))', $literal($bMin), $literal($bMax)));
                        foreach ($operations as $name => $compute) {
                            $values = [];
                            foreach (array_filter($bounds, static fn (int $value): bool => $value >= $aMin && $value <= $aMax) as $a) {
                                foreach (array_filter($bounds, static fn (int $value): bool => $value >= $bMin && $value <= $bMax) as $b) {
                                    $values[] = $compute($a, $b);
                                }
                            }
                            $term = sprintf('(%s x y)', $name);
                            $fits = array_filter($values, static fn (int|float|null $value): bool => !is_int($value)) === [];
                            if ($prover->proves('true', sprintf(self::INT, $term))) {
                                ++$settled;
                                self::assertTrue($fits, sprintf('%s leaves the int range for x in [%d, %d] and y in [%d, %d]', $term, $aMin, $aMax, $bMin, $bMax));
                            }
                            foreach (array_filter($values, is_int(...)) as $value) {
                                self::assertFalse($prover->proves('true', sprintf('(not (= %s %s))', $term, $literal($value))), sprintf('%s can be %d', $term, $value));
                            }
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(1000, $settled);
    }
}

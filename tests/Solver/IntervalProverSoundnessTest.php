<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Solver;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\Term;
use PhpstanContracts\Tests\Support\RequiresZ3;
use PhpstanContracts\Tests\Support\Z3Evaluator;
use PhpstanContracts\Translate\DomainBuilder;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\VarSpec;
use PhpstanContracts\Solver\ScriptRenderer;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * An obligation that the bounds settle is never sent to Z3, so a mistake there would hide a bug. Here
 * Z3 is asked anyway, on random methods: whatever the bounds settle, Z3 must prove from the same script.
 */
final class IntervalProverSoundnessTest extends TestCase
{
    use RequiresZ3;

    private const METHODS = 150;

    /** The bounds that are at, or next to, where an operation changes its sign or leaves the int range. */
    private const BOUNDS = [PHP_INT_MIN, PHP_INT_MIN + 1, -4_000_000_000, -100, -7, -2, -1, 0, 1, 2, 3, 10, 100, 4_000_000_000, PHP_INT_MAX - 1, PHP_INT_MAX];

    private Randomizer $random;

    public function testZ3ProvesEverythingThatTheBoundsSettle(): void
    {
        $z3 = new Z3Evaluator($this->requireZ3());
        $this->random = new Randomizer(new Mt19937(20_261_215));

        $settled = $asked = 0;
        for ($method = 0; $method < self::METHODS; ++$method) {
            [$encoding, $claims] = $this->method();
            $formulas = [];
            foreach ($claims as [$path, $goal]) {
                ++$asked;
                if ($encoding->isSettledByBounds($path, $goal)) {
                    ++$settled;
                    $formulas[] = Smt::implies($path, $goal)->smt;
                }
            }
            if ($formulas === []) {
                continue;
            }
            $answers = $z3->holds($formulas, [...(new ScriptRenderer())->declarations($encoding), ...$encoding->commands()]);
            foreach ($answers as $index => $holds) {
                self::assertTrue($holds, sprintf("Method %d: Z3 does not prove %s from\n%s", $method, $formulas[$index], implode("\n", $encoding->commands())));
            }
        }

        self::assertGreaterThan($asked / 10, $settled, 'the bounds settle enough of the claims for the test to mean something');
        self::assertLessThan($asked, $settled, 'and not all of them');
    }

    /**
     * A random method: inputs with bounds, a precondition, then assignments and branches.
     *
     * @return array{Encoding, list<array{Term, Term}>} the encoding, and the claims made about it: a path condition and a goal
     */
    private function method(): array
    {
        $encoding = new Encoding();
        $domains = new DomainBuilder();
        $terms = [Smt::int(0), Smt::int($this->bound()), Smt::int($this->random->getInt(-3, 12))];
        for ($input = 0; $input < 3; ++$input) {
            $term = $encoding->declareInput('x', Sort::int());
            $encoding->assert($domains->constraint($this->range(), $term, true));
            $terms[] = $term;
        }
        // An unbounded integer with only a one-sided precondition, to exercise half-bounded divisors in quotient().
        $half = $encoding->declareInput('h', Sort::int());
        $encoding->assert($this->random->getInt(0, 1) === 0
            ? Smt::compare('>=', $half, Smt::int($this->random->getInt(1, 5)))
            : Smt::compare('<=', $half, Smt::int($this->random->getInt(-5, -1))));
        $terms[] = $half;
        $element = $this->range();
        $listSpec = new VarSpec(Sort::list(Sort::int()), element: $element);
        $list = $encoding->declareInput('l', $listSpec->sort);
        $encoding->assert($domains->constraint($listSpec, $list, true));
        $encoding->registerInput($list, $listSpec);
        $terms[] = Smt::listLength($list);
        if ($this->random->getInt(0, 1) === 1) {
            $encoding->assert($this->condition($terms));
        }
        $encoding->endAssumptions();

        $path = Smt::bool(true);
        $claims = [];
        for ($step = 0; $step < 12; ++$step) {
            $left = $this->pick($terms);
            $right = $this->pick($terms);
            switch ($this->random->getInt(0, 9)) {
                case 0:
                    $path = $encoding->define('pc', Smt::all($path, $encoding->define('cond', $this->condition($terms))));
                    break;
                case 1:
                    $key = $this->random->getInt(0, 3);
                    $value = Smt::listItem($list, Smt::int($key));
                    if ($this->random->getInt(0, 3) !== 0) {
                        $path = $encoding->define('pc', Smt::all($path, Smt::compare('<', Smt::int($key), Smt::listLength($list))));
                    }
                    $terms[] = $encoding->define('elem', $value);
                    break;
                case 2:
                    $terms[] = $encoding->define('m', Smt::ite($this->condition($terms), $left, $right));
                    break;
                case 3:
                    $terms[] = $encoding->define('min', Smt::ite(Smt::compare('<=', $left, $right), $left, $right));
                    break;
                case 4:
                    $terms[] = $encoding->define('abs', Smt::ite(Smt::compare('>=', $left, Smt::int(0)), $left, Smt::negate($left)));
                    break;
                case 5:
                    // A product by a literal, which keeps the question linear for Z3.
                    $terms[] = $encoding->define('t', Smt::arithmetic('*', $left, Smt::int($this->bound())));
                    break;
                case 6:
                    $terms[] = $encoding->define('mod', Smt::call('php_mod', Sort::int(), $left, Smt::int($this->bound())));
                    break;
                case 7:
                    $terms[] = $encoding->define('div', Smt::call('php_intdiv', Sort::int(), $left, Smt::int($this->bound())));
                    break;
                default:
                    $terms[] = $encoding->define('t', Smt::arithmetic($this->random->getInt(0, 1) === 1 ? '+' : '-', $left, $right));
            }
            $value = $terms[count($terms) - 1];
            $claims[] = [$path, Smt::inRange($value, PHP_INT_MIN, PHP_INT_MAX)];
            $claims[] = [$path, Smt::not(Smt::eq($this->pick($terms), Smt::int(0)))];
            $claims[] = [$path, $this->condition($terms)];
            $claims[] = [$path, Smt::hasKey($list, Smt::int($this->random->getInt(0, 3)))];
        }

        return [$encoding, $claims];
    }

    /**
     * @param non-empty-list<Term> $terms
     */
    private function condition(array $terms): Term
    {
        $left = $this->pick($terms);
        $right = $this->pick($terms);
        $condition = match ($this->random->getInt(0, 5)) {
            0 => Smt::compare('<', $left, $right),
            1 => Smt::compare('<=', $left, $right),
            2 => Smt::compare('>', $left, $right),
            3 => Smt::compare('>=', $left, $right),
            default => Smt::eq($left, Smt::int($this->bound())),
        };
        if ($this->random->getInt(0, 1) === 1) {
            $condition = Smt::not($condition);
        }

        return match ($this->random->getInt(0, 7)) {
            0 => Smt::all($condition, $this->condition($terms)),
            1 => Smt::any($condition, $this->condition($terms)),
            default => $condition,
        };
    }

    private function range(): VarSpec
    {
        $bounds = [$this->bound(), $this->bound()];
        sort($bounds);

        return new VarSpec(Sort::int(), $bounds[0], $bounds[1]);
    }

    private function bound(): int
    {
        return self::BOUNDS[$this->random->getInt(0, count(self::BOUNDS) - 1)];
    }

    /**
     * @param non-empty-list<Term> $terms
     */
    private function pick(array $terms): Term
    {
        return $terms[$this->random->getInt(0, count($terms) - 1)];
    }
}

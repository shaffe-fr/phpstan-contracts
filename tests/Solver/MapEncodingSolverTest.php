<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Solver;

use PhpstanContracts\Report\CounterexampleFormatter;
use PhpstanContracts\Report\ValueFormatter;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\Term;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Solver\SolverResult;
use PhpstanContracts\Solver\Verdict;
use PhpstanContracts\Solver\Z3Runner;
use PhpstanContracts\Tests\Support\RequiresZ3;
use PhpstanContracts\Translate\DomainBuilder;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\EnsuresCheck;
use PhpstanContracts\Translate\VarSpec;
use PHPUnit\Framework\TestCase;

/**
 * The ordered map encoding is only useful if Z3 decides it: the measured checks of its design, run
 * through the same declarations, domains and key instances as a verified method. Every answer is
 * `sat` or `unsat`, never `unknown`.
 */
final class MapEncodingSolverTest extends TestCase
{
    use RequiresZ3;

    private Z3Runner $runner;

    protected function setUp(): void
    {
        $this->runner = new Z3Runner($this->requireZ3(), 60000);
    }

    /**
     * @param callable(Encoding, Term, Term): list<Term> $claims the properties to prove, given the encoding, the map and the key
     * @return list<SolverResult> the assumptions, then one result per claim
     */
    private function check(Sort $map, VarSpec $spec, callable $claims): array
    {
        $encoding = new Encoding();
        $term = $encoding->declareInput('m', $map);
        $encoding->assert((new DomainBuilder())->constraint($spec, $term, true));
        $encoding->registerMap($term, $spec);
        $key = $encoding->fresh('k', $map->key ?? Sort::string());
        $encoding->registerKey($key);
        $encoding->endAssumptions();
        foreach ($claims($encoding, $term, $key) as $index => $claim) {
            $encoding->ensures[] = new EnsuresCheck('claim ' . $index, $index, $claim);
        }
        $renderer = new ScriptRenderer();

        return $this->runner->run($renderer->render($encoding), $renderer->checkCount($encoding));
    }

    /**
     * @param list<SolverResult> $results
     * @param list<Verdict> $expected the verdicts after the assumptions
     */
    private static function assertVerdicts(array $results, array $expected): void
    {
        self::assertSame(Verdict::Sat, $results[0]->verdict, 'the domain of the input is satisfiable');
        self::assertSame($expected, array_map(static fn (SolverResult $result): Verdict => $result->verdict, array_slice($results, 1)));
    }

    private static function rates(): VarSpec
    {
        return new VarSpec(
            Sort::map(Sort::string(), Sort::int()),
            element: new VarSpec(Sort::int(), 0, 100),
            key: new VarSpec(Sort::string()),
        );
    }

    public function testAGuardedReadIsInTheRangeOfTheValueTypeAndNoTighter(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $results = $this->check($map, self::rates(), static fn (Encoding $e, Term $m, Term $k): array => [
            Smt::implies(Smt::mapHasKey($m, $k), Smt::compare('<=', Smt::mapValue($m, $k), Smt::int(100))),
            Smt::implies(Smt::mapHasKey($m, $k), Smt::compare('<=', Smt::mapValue($m, $k), Smt::int(50))),
        ]);

        self::assertVerdicts($results, [Verdict::Unsat, Verdict::Sat]);
    }

    public function testTheCountAndTheKeysAgree(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $results = $this->check($map, self::rates(), static function (Encoding $e, Term $m, Term $k): array {
            $a = Smt::stringLiteral('a');
            $b = Smt::stringLiteral('b');
            $e->registerKey($a);
            $e->registerKey($b);

            return [
                // An empty map has no key.
                Smt::implies(Smt::eq(Smt::mapLength($m), Smt::int(0)), Smt::not(Smt::mapHasKey($m, $k))),
                // Two different keys make two entries.
                Smt::implies(Smt::all(Smt::mapHasKey($m, $a), Smt::mapHasKey($m, $b)), Smt::compare('>=', Smt::mapLength($m), Smt::int(2))),
                // With one entry and no 'b', the entry is not 'b'.
                Smt::implies(
                    Smt::all(Smt::eq(Smt::mapLength($m), Smt::int(1)), Smt::not(Smt::mapHasKey($m, $b))),
                    Smt::not(Smt::eq(Smt::mapKeyAt($m, Smt::int(0)), $b)),
                ),
                // A map with the key 'a' and one entry can have 'a' as its only entry.
                Smt::not(Smt::all(Smt::mapHasKey($m, $a), Smt::eq(Smt::mapLength($m), Smt::int(1)), Smt::eq(Smt::mapValue($m, $a), Smt::int(5)))),
            ];
        });

        self::assertVerdicts($results, [Verdict::Unsat, Verdict::Unsat, Verdict::Unsat, Verdict::Sat]);
    }

    public function testAStringValueReadFromAMapIsAByteStringAndKeepsItsAccessoryType(): void
    {
        $map = Sort::map(Sort::string(), Sort::string());
        $spec = new VarSpec($map, element: new VarSpec(Sort::string(), nonEmpty: true), key: new VarSpec(Sort::string()));
        $results = $this->check($map, $spec, static fn (Encoding $e, Term $m, Term $k): array => [
            Smt::implies(Smt::mapHasKey($m, $k), new Term(sprintf('(<= (str.to_code (str.at %s 0)) 255)', Smt::mapValue($m, $k)->smt), Sort::bool())),
            Smt::implies(Smt::mapHasKey($m, $k), Smt::compare('>', Smt::length(Smt::mapValue($m, $k)), Smt::int(0))),
            Smt::implies(Smt::mapHasKey($m, $k), Smt::not(new Term(sprintf('(str.prefixof "EUR" %s)', Smt::mapValue($m, $k)->smt), Sort::bool()))),
        ]);

        self::assertVerdicts($results, [Verdict::Unsat, Verdict::Unsat, Verdict::Sat]);
    }

    public function testAnIntKeyedMapWithSixtyFourBitKeysIsDecided(): void
    {
        $map = Sort::map(Sort::int(), Sort::int());
        $spec = new VarSpec($map, element: new VarSpec(Sort::int(), 0, 100), key: new VarSpec(Sort::int()));
        $results = $this->check($map, $spec, static function (Encoding $e, Term $m, Term $k): array {
            $other = $e->fresh('j', Sort::int());
            $e->registerKey($other);

            return [
                Smt::implies(Smt::mapHasKey($m, $k), Smt::compare('<=', Smt::mapValue($m, $k), Smt::int(50))),
                Smt::implies(Smt::mapHasKey($m, $k), Smt::compare('<=', Smt::mapValue($m, $k), Smt::int(100))),
                Smt::implies(
                    Smt::all(Smt::mapHasKey($m, $k), Smt::mapHasKey($m, $other)),
                    Smt::compare('<=', Smt::arithmetic('+', Smt::mapValue($m, $k), Smt::mapValue($m, $other)), Smt::int(200)),
                ),
                Smt::implies(Smt::mapHasKey($m, $k), Smt::inRange($k, PHP_INT_MIN, PHP_INT_MAX)),
            ];
        });

        self::assertVerdicts($results, [Verdict::Sat, Verdict::Unsat, Verdict::Unsat, Verdict::Unsat]);
    }

    public function testALiteralKeyDomainOfAnInputMapHoldsAtEveryKeyAndIsViolatedByANewKey(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $spec = new VarSpec(
            $map,
            element: new VarSpec(Sort::int()),
            key: new VarSpec(Sort::string(), alternatives: [
                new VarSpec(Sort::string(), constant: 'kg'),
                new VarSpec(Sort::string(), constant: 'g'),
            ]),
        );
        $results = $this->check($map, $spec, static fn (Encoding $e, Term $m, Term $k): array => [
            Smt::implies(Smt::mapHasKey($m, $k), Smt::any(Smt::eq($k, Smt::stringLiteral('kg')), Smt::eq($k, Smt::stringLiteral('g')))),
            Smt::not(Smt::mapHasKey($m, $k)),
        ]);

        self::assertVerdicts($results, [Verdict::Unsat, Verdict::Sat]);
    }

    public function testACounterexampleOfAMapReadsBackAsAPhpLiteral(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $encoding = new Encoding();
        $term = $encoding->declareInput('rates', $map);
        $encoding->assert((new DomainBuilder())->constraint(self::rates(), $term, true));
        $encoding->registerMap($term, self::rates());
        $key = $encoding->fresh('k', Sort::string());
        $encoding->registerKey($key);
        $encoding->endAssumptions();
        $encoding->ensures[] = new EnsuresCheck('claim', 1, Smt::implies(
            Smt::all(Smt::eq(Smt::mapLength($term), Smt::int(1)), Smt::mapHasKey($term, $key)),
            Smt::compare('<=', Smt::mapValue($term, $key), Smt::int(50)),
        ));
        $renderer = new ScriptRenderer();
        $results = $this->runner->run($renderer->render($encoding), $renderer->checkCount($encoding));

        self::assertSame(Verdict::Sat, $results[1]->verdict);
        $text = (new CounterexampleFormatter(new ValueFormatter()))->format($encoding, $results[1]->values, false);
        self::assertMatchesRegularExpression('/^\$rates = \[(\'[^\']*\'|-?\d+) => (5[1-9]|[6-9]\d|100)\]$/', $text);
    }
}

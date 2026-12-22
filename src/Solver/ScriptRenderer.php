<?php

declare(strict_types=1);

namespace PhpstanContracts\Solver;

use PhpstanContracts\Smt\EnumSort;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PhpstanContracts\Smt\Term;
use PhpstanContracts\Translate\Encoding;

/**
 * Renders an {@see Encoding} as one SMT-LIB script containing every check.
 *
 * Checks come out in a fixed order, each introduced by an `@@<index>` marker:
 * satisfiability of the assumptions, then each obligation, then each postcondition,
 * then each `#[Throws]` condition, then the return type.
 * An obligation that has been checked is assumed for the checks after it, so one
 * mistake is reported once instead of cascading.
 */
final class ScriptRenderer
{
    private const PRELUDE = <<<'SMT'
        (define-fun php_abs ((x Int)) Int (ite (>= x 0) x (- x)))
        (define-fun php_intdiv ((a Int) (b Int)) Int
          (ite (>= a 0)
               (ite (>= b 0) (div a b) (- (div a (- b))))
               (ite (>= b 0) (- (div (- a) b)) (div (- a) (- b)))))
        (define-fun php_floordiv ((a Int) (b Int)) Int (ite (>= b 0) (div a b) (div (- a) (- b))))
        (define-fun php_ceildiv ((a Int) (b Int)) Int (ite (>= b 0) (- (div (- a) b)) (- (div a (- b)))))
        (define-fun php_mod ((a Int) (b Int)) Int
          (ite (>= a 0) (mod a (php_abs b)) (- (mod (- a) (php_abs b)))))
        (define-fun php_int_to_string ((n Int)) String
          (ite (>= n 0) (str.from_int n) (str.++ "-" (str.from_int (- n)))))
        (define-fun php_int_like_re () (RegEx String) (re.union (str.to_re "0") (re.++ (re.range "1" "9") ((_ re.loop 0 17) (re.range "0" "9"))) (re.union (re.++ (re.range "1" "8") ((_ re.loop 18 18) (re.range "0" "9"))) (re.++ (str.to_re "9") (re.range "0" "1") ((_ re.loop 17 17) (re.range "0" "9"))) (re.++ (str.to_re "92") (re.range "0" "1") ((_ re.loop 16 16) (re.range "0" "9"))) (re.++ (str.to_re "922") (re.range "0" "2") ((_ re.loop 15 15) (re.range "0" "9"))) (re.++ (str.to_re "9223") (re.range "0" "2") ((_ re.loop 14 14) (re.range "0" "9"))) (re.++ (str.to_re "92233") (re.range "0" "6") ((_ re.loop 13 13) (re.range "0" "9"))) (re.++ (str.to_re "922337") (re.range "0" "1") ((_ re.loop 12 12) (re.range "0" "9"))) (re.++ (str.to_re "92233720") (re.range "0" "2") ((_ re.loop 10 10) (re.range "0" "9"))) (re.++ (str.to_re "922337203") (re.range "0" "5") ((_ re.loop 9 9) (re.range "0" "9"))) (re.++ (str.to_re "9223372036") (re.range "0" "7") ((_ re.loop 8 8) (re.range "0" "9"))) (re.++ (str.to_re "92233720368") (re.range "0" "4") ((_ re.loop 7 7) (re.range "0" "9"))) (re.++ (str.to_re "922337203685") (re.range "0" "3") ((_ re.loop 6 6) (re.range "0" "9"))) (re.++ (str.to_re "9223372036854") (re.range "0" "6") ((_ re.loop 5 5) (re.range "0" "9"))) (re.++ (str.to_re "92233720368547") (re.range "0" "6") ((_ re.loop 4 4) (re.range "0" "9"))) (re.++ (str.to_re "922337203685477") (re.range "0" "4") ((_ re.loop 3 3) (re.range "0" "9"))) (re.++ (str.to_re "9223372036854775") (re.range "0" "7") ((_ re.loop 2 2) (re.range "0" "9"))) (re.++ (str.to_re "922337203685477580") (re.range "0" "6")) (str.to_re "9223372036854775807")) (re.++ (str.to_re "-") (re.union (re.++ (re.range "1" "9") ((_ re.loop 0 17) (re.range "0" "9"))) (re.union (re.++ (re.range "1" "8") ((_ re.loop 18 18) (re.range "0" "9"))) (re.++ (str.to_re "9") (re.range "0" "1") ((_ re.loop 17 17) (re.range "0" "9"))) (re.++ (str.to_re "92") (re.range "0" "1") ((_ re.loop 16 16) (re.range "0" "9"))) (re.++ (str.to_re "922") (re.range "0" "2") ((_ re.loop 15 15) (re.range "0" "9"))) (re.++ (str.to_re "9223") (re.range "0" "2") ((_ re.loop 14 14) (re.range "0" "9"))) (re.++ (str.to_re "92233") (re.range "0" "6") ((_ re.loop 13 13) (re.range "0" "9"))) (re.++ (str.to_re "922337") (re.range "0" "1") ((_ re.loop 12 12) (re.range "0" "9"))) (re.++ (str.to_re "92233720") (re.range "0" "2") ((_ re.loop 10 10) (re.range "0" "9"))) (re.++ (str.to_re "922337203") (re.range "0" "5") ((_ re.loop 9 9) (re.range "0" "9"))) (re.++ (str.to_re "9223372036") (re.range "0" "7") ((_ re.loop 8 8) (re.range "0" "9"))) (re.++ (str.to_re "92233720368") (re.range "0" "4") ((_ re.loop 7 7) (re.range "0" "9"))) (re.++ (str.to_re "922337203685") (re.range "0" "3") ((_ re.loop 6 6) (re.range "0" "9"))) (re.++ (str.to_re "9223372036854") (re.range "0" "6") ((_ re.loop 5 5) (re.range "0" "9"))) (re.++ (str.to_re "92233720368547") (re.range "0" "6") ((_ re.loop 4 4) (re.range "0" "9"))) (re.++ (str.to_re "922337203685477") (re.range "0" "4") ((_ re.loop 3 3) (re.range "0" "9"))) (re.++ (str.to_re "9223372036854775") (re.range "0" "7") ((_ re.loop 2 2) (re.range "0" "9"))) (re.++ (str.to_re "922337203685477580") (re.range "0" "7")) (str.to_re "9223372036854775808"))))))
        (define-fun php_int_like ((s String)) Bool (str.in_re s php_int_like_re))
        (define-fun php_numeric_re () (RegEx String) (re.++ (re.* (re.union (str.to_re " ") (str.to_re "\u{9}") (str.to_re "\u{a}") (str.to_re "\u{d}") (str.to_re "\u{b}") (str.to_re "\u{c}"))) (re.opt (re.union (str.to_re "+") (str.to_re "-"))) (re.union (re.++ (re.+ (re.range "0" "9")) (re.opt (re.++ (str.to_re ".") (re.* (re.range "0" "9"))))) (re.++ (str.to_re ".") (re.+ (re.range "0" "9")))) (re.opt (re.++ (re.union (str.to_re "e") (str.to_re "E")) (re.opt (re.union (str.to_re "+") (str.to_re "-"))) (re.+ (re.range "0" "9")))) (re.* (re.union (str.to_re " ") (str.to_re "\u{9}") (str.to_re "\u{a}") (str.to_re "\u{d}") (str.to_re "\u{b}") (str.to_re "\u{c}")))))
        (define-fun php_numeric ((s String)) Bool (str.in_re s php_numeric_re))
        SMT;

    /**
     * PHP strings are byte strings: under `:encoding ascii` the characters of Z3 strings are 0..255, so every string
     * of a model is one PHP can hold, with no constraint to assert.
     */
    private const HEADER = ['(set-option :produce-models true)', '(set-option :encoding ascii)'];

    /** The sum of the first `n` cells of an array, for `array_sum()` over a `list<int>`. */
    private const LIST_SUM = '(define-fun-rec sum_List_Int ((a (Array Int Int)) (n Int)) Int (ite (<= n 0) 0 (+ (sum_List_Int a (- n 1)) (select a (- n 1)))))';

    /**
     * Z3 answers the checks of a script with `push`/`pop` with its incremental solver, which with
     * quantifiers gives up at the timeout. This hands a check to the other solver after 1000 ms, or after
     * a quarter of a limit that is shorter than four times that, which would otherwise leave the other
     * solver little or no time. Both are sound: the option changes which checks are answered, never what
     * an answer means.
     */
    private const SOLVER_FALLBACK = '(set-option :combined_solver.solver2_timeout %d)';

    /**
     * @param int $timeoutMs the limit of one check, `parameters.contracts.timeoutMs`
     */
    public function __construct(private readonly int $timeoutMs = 10_000)
    {
    }

    public function checkCount(Encoding $encoding): int
    {
        return 1 + count($encoding->obligations) + count($encoding->ensures) + count($encoding->throwsChecks) + ($encoding->returnTypeCheck === null ? 0 : 1);
    }

    /**
     * @param list<int> $skipped the checks that are not asked: their assumptions stay, so that the others
     *                           mean what they do in the whole script, and they have no answer in the output
     */
    public function render(Encoding $encoding, array $skipped = []): string
    {
        $lines = [...self::HEADER];
        if ($encoding->needsSolverFallback) {
            $lines[] = sprintf(self::SOLVER_FALLBACK, min(1000, max(100, intdiv($this->timeoutMs, 4))));
        }
        array_push($lines, ...$this->declarations($encoding));

        $lines[] = self::PRELUDE;

        $commands = $encoding->commands();
        $totalCommands = count($commands);
        $boundary = $encoding->assumptionBoundary() ?? $totalCommands;
        array_push($lines, ...array_slice($commands, 0, $boundary));

        $index = 0;
        if (!in_array($index, $skipped, true)) {
            array_push($lines, '(echo "@@0")', '(check-sat)');
        }
        ++$index;

        $violations = $this->violations($encoding);
        $obligationCount = count($encoding->obligations);

        // Floating-point checks are 10-25x faster in Z3's non-incremental QF_FP bit-blasting solver:
        // `(reset-assertions)` keeps every declaration intact while leaving incremental mode between checks.
        if ($this->usesFloat($encoding, $commands, $violations)) {
            $declaredUpTo = $boundary;
            $assumedSoFar = [];
            foreach ($violations as $position => [$violation, $assumed]) {
                $targetBoundary = $position < $obligationCount
                    ? max($boundary, $encoding->obligationBoundary($position))
                    : $totalCommands;
                if ($targetBoundary > $declaredUpTo) {
                    for ($i = $declaredUpTo; $i < $targetBoundary; ++$i) {
                        if (str_starts_with($commands[$i], '(declare-const ')) {
                            $lines[] = $commands[$i];
                        }
                    }
                    $declaredUpTo = $targetBoundary;
                }
                if (!in_array($index, $skipped, true)) {
                    $lines[] = '(reset-assertions)';
                    for ($i = 0; $i < $targetBoundary; ++$i) {
                        if (str_starts_with($commands[$i], '(assert ')) {
                            $lines[] = $commands[$i];
                        }
                    }
                    array_push($lines, ...$assumedSoFar);
                    $observed = implode(' ', $encoding->observedTermsUpTo($targetBoundary));
                    $lines[] = sprintf('(echo "@@%d")', $index);
                    $lines[] = '(assert ' . $violation->smt . ')';
                    $lines[] = '(check-sat)';
                    if ($observed !== '') {
                        $lines[] = "(get-value ($observed))";
                    }
                }
                ++$index;
                if ($assumed !== null) {
                    $assumedSoFar[] = '(assert ' . $assumed->smt . ')';
                }
            }

            return implode("\n", $lines) . "\n";
        }

        // For methods with unrolled loops, emit body commands lazily up to each obligation's command
        // boundary so earlier obligations are checked before later iterations and later loops enter Z3.
        $lazyBoundaries = $encoding->unrolledLoops() !== [];
        if (!$lazyBoundaries) {
            array_push($lines, ...array_slice($commands, $boundary));
            $emitted = $totalCommands;
        } else {
            $emitted = $boundary;
        }

        foreach ($violations as $position => [$violation, $assumed]) {
            if ($lazyBoundaries) {
                $targetBoundary = $position < $obligationCount
                    ? max($emitted, $encoding->obligationBoundary($position))
                    : $totalCommands;
                if ($targetBoundary > $emitted) {
                    array_push($lines, ...array_slice($commands, $emitted, $targetBoundary - $emitted));
                    $emitted = $targetBoundary;
                }
            }
            if (!in_array($index, $skipped, true)) {
                $observed = implode(' ', $encoding->observedTermsUpTo($emitted));
                array_push($lines, ...$this->check($index, $violation, $observed));
            }
            ++$index;
            if ($assumed !== null) {
                $lines[] = '(assert ' . $assumed->smt . ')';
            }
        }
        if ($emitted < $totalCommands) {
            array_push($lines, ...array_slice($commands, $emitted));
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * A script with one check, number 0, that asks again for the check `$check` of {@see self::render()}
     * with the length of every list in the model bounded by `$maxLength`. It holds what the main
     * script assumes before that check: the commands, and the obligations that come earlier. A
     * model of it is therefore a model of the main check, only with shorter lists.
     */
    public function renderBoundedCheck(Encoding $encoding, int $check, int $maxLength): string
    {
        $commands = $encoding->commands();
        $totalCommands = count($commands);
        $obligationCount = count($encoding->obligations);
        $targetBoundary = $check >= 1 && $check <= $obligationCount
            ? max($encoding->assumptionBoundary() ?? 0, $encoding->obligationBoundary($check - 1))
            : $totalCommands;

        $lines = [...self::HEADER, ...$this->declarations($encoding), self::PRELUDE, ...array_slice($commands, 0, $targetBoundary)];

        // Check 0 is the satisfiability of the assumptions, so the check n is the violation n - 1.
        $violations = $this->violations($encoding);
        foreach (array_slice($violations, 0, max(0, $check - 1)) as [, $assumed]) {
            if ($assumed !== null) {
                $lines[] = '(assert ' . $assumed->smt . ')';
            }
        }

        [$violation] = $violations[$check - 1] ?? throw new \LogicException('There is no check number ' . $check . '.');
        $lines[] = '(echo "@@0")';
        $lines[] = '(push 1)';
        $lines[] = '(assert ' . $violation->smt . ')';
        foreach ($encoding->lengthProbes($targetBoundary) as $length) {
            $lines[] = sprintf('(assert (<= %s %d))', $length, $maxLength);
        }
        $lines[] = '(check-sat)';
        $observed = implode(' ', $encoding->observedTermsUpTo($targetBoundary));
        if ($observed !== '') {
            $lines[] = '(get-value (' . $observed . '))';
        }
        $lines[] = '(pop 1)';

        return implode("\n", $lines) . "\n";
    }

    /**
     * A script with one check, number 0, that asks again for the check `$check` of {@see self::render()},
     * alone and with Z3's default options. It holds what the main script assumes before that check: the
     * commands, and the obligations that come earlier, so its answer is the answer to the same question.
     *
     * The check has no `push`/`pop`: a script that never pushes is answered by Z3's non-incremental
     * solver, which decides some checks that the incremental one leaves `unknown`. It is the same
     * question, so the answer means the same; only the way Z3 searches changes.
     *
     * `$case` is one case of a split of the check by the length of a list, see {@see CaseSplit}. It is
     * placed right after the commands, before the assumptions of the earlier obligations, where Z3
     * decides the cases fastest; where it goes does not change what the script asks. A case only
     * restricts the models of a check after the satisfiability of the assumptions, whose script does
     * not hold the whole body: it takes none.
     */
    public function renderSingleCheck(Encoding $encoding, int $check, ?SplitCase $case = null): string
    {
        return $this->renderSingleCheckFrom(
            $encoding,
            $check,
            $case,
            [...self::HEADER, ...$this->declarations($encoding), self::PRELUDE],
            $encoding->commands(),
            $this->violations($encoding),
        );
    }

    /**
     * Renders every check's single-check script in one pass, reusing the shared header, commands and
     * violations so that checking `rememberUndecided` on a large method does not rebuild them per check.
     *
     * @return list<string> one single-check script per check, identical to {@see self::renderSingleCheck()}
     */
    public function renderAllSingleChecks(Encoding $encoding): array
    {
        $header = [...self::HEADER, ...$this->declarations($encoding), self::PRELUDE];
        $commands = $encoding->commands();
        $violations = $this->violations($encoding);
        $count = $this->checkCount($encoding);

        $scripts = [];
        for ($check = 0; $check < $count; ++$check) {
            $scripts[] = $this->renderSingleCheckFrom($encoding, $check, null, $header, $commands, $violations);
        }

        return $scripts;
    }

    /**
     * @param list<string> $header
     * @param list<string> $commands
     * @param list<array{Term, Term|null}> $violations
     */
    private function renderSingleCheckFrom(Encoding $encoding, int $check, ?SplitCase $case, array $header, array $commands, array $violations): string
    {
        $lines = $header;
        $totalCommands = count($commands);
        if ($check === 0) {
            if ($case !== null) {
                throw new \LogicException('The satisfiability of the assumptions is not split by length.');
            }
            $boundary = $encoding->assumptionBoundary() ?? $totalCommands;
            array_push($lines, ...array_slice($commands, 0, $boundary));
            $observed = implode(' ', $encoding->observedTermsUpTo($boundary));
            array_push($lines, '(echo "@@0")', '(check-sat)');
            if ($observed !== '') {
                $lines[] = "(get-value ($observed))";
            }

            return implode("\n", $lines) . "\n";
        }

        $obligationCount = count($encoding->obligations);
        $targetBoundary = $check <= $obligationCount
            ? max($encoding->assumptionBoundary() ?? 0, $encoding->obligationBoundary($check - 1))
            : $totalCommands;
        if ($case !== null) {
            $targetBoundary = max($targetBoundary, $encoding->splitLengthBoundary());
        }

        array_push($lines, ...array_slice($commands, 0, $targetBoundary));
        if ($case !== null) {
            $lines[] = $case->assertion;
        }
        foreach (array_slice($violations, 0, $check - 1) as [, $assumed]) {
            if ($assumed !== null) {
                $lines[] = '(assert ' . $assumed->smt . ')';
            }
        }
        [$violation] = $violations[$check - 1] ?? throw new \LogicException('There is no check number ' . $check . '.');
        $observed = implode(' ', $encoding->observedTermsUpTo($targetBoundary));
        array_push($lines, '(echo "@@0")', '(assert ' . $violation->smt . ')', '(check-sat)');
        if ($observed !== '') {
            $lines[] = "(get-value ($observed))";
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * What each check after the satisfiability of the assumptions asks Z3 to find, in script
     * order, and for an obligation what holds once it has been checked.
     *
     * @return list<array{Term, Term|null}> the violation, and the assumption that follows an obligation
     */
    private function violations(Encoding $encoding): array
    {
        $violations = [];
        foreach ($encoding->obligations as $obligation) {
            $violations[] = [
                Smt::all($obligation->pathCondition, Smt::not($obligation->goal)),
                Smt::implies($obligation->pathCondition, $obligation->goal),
            ];
        }
        foreach ($encoding->ensures as $ensures) {
            $violations[] = [Smt::not($ensures->term), null];
        }
        foreach ($encoding->throwsChecks as $throws) {
            $violations[] = [$throws->violation, null];
        }
        if ($encoding->returnTypeCheck !== null) {
            $check = $encoding->returnTypeCheck;
            $violations[] = [Smt::all($check->pathCondition, Smt::not($check->goal)), null];
        }

        return $violations;
    }

    /**
     * Whether the script contains any IEEE-754 floating-point sort or operation (including
     * float literals/conversions in methods whose declared parameters and return type are ints/bools).
     *
     * @param list<string> $commands
     * @param list<array{Term, Term|null}> $violations
     */
    private function usesFloat(Encoding $encoding, array $commands, array $violations): bool
    {
        if ($encoding->usesFloat()) {
            return true;
        }
        foreach ($commands as $command) {
            if (str_contains($command, 'to_fp') || str_contains($command, '(fp.')) {
                return true;
            }
        }
        foreach ($violations as [$violation]) {
            if (str_contains($violation->smt, 'to_fp') || str_contains($violation->smt, '(fp.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The datatypes of the encoding, then the functions on its enums.
     *
     * @return list<string>
     */
    public function declarations(Encoding $encoding): array
    {
        $lines = [];
        foreach ($encoding->datatypes() as $sort) {
            $lines[] = $this->datatypeDeclaration($sort);
        }
        if ($encoding->listSumRequired()) {
            $lines[] = self::LIST_SUM;
        }
        foreach ($encoding->enumFunctions() as [$enum, $function]) {
            $lines[] = $this->enumFunction($enum, $function);
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function check(int $index, Term $assumption, string $observed): array
    {
        $lines = [
            sprintf('(echo "@@%d")', $index),
            '(push 1)',
            '(assert ' . $assumption->smt . ')',
            '(check-sat)',
        ];
        if ($observed !== '') {
            $lines[] = "(get-value ($observed))";
        }
        $lines[] = '(pop 1)';

        return $lines;
    }

    private function datatypeDeclaration(Sort $sort): string
    {
        if ($sort->kind === SortKind::Enum && $sort->enum !== null) {
            $constructors = array_map(
                static fn (int|string $case): string => '(' . $sort->enum->constructorOf((string) $case) . ')',
                array_keys($sort->enum->cases),
            );

            return sprintf('(declare-datatypes ((%s 0)) ((%s)))', $sort->smt, implode(' ', $constructors));
        }

        if ($sort->kind === SortKind::Nullable && $sort->inner !== null) {
            return sprintf(
                '(declare-datatypes ((%1$s 0)) (((none_%1$s) (some_%1$s (val_%1$s %2$s)))))',
                $sort->smt,
                $sort->inner->smt,
            );
        }

        if ($sort->kind === SortKind::Record && $sort->record !== null) {
            $fields = [];
            foreach ($sort->record->fields as $name => $fieldSort) {
                $fields[] = sprintf('(%s %s)', $sort->record->accessor((string) $name), $fieldSort->smt);
            }

            return sprintf(
                '(declare-datatypes ((%s 0)) (((%s %s))))',
                $sort->smt,
                $sort->record->constructorName(),
                implode(' ', $fields),
            );
        }

        if ($sort->kind === SortKind::List && $sort->element !== null) {
            return sprintf(
                '(declare-datatypes ((%1$s 0)) (((mk_%1$s (%1$s_len Int) (%1$s_items (Array Int %2$s))))))',
                $sort->smt,
                $sort->element->smt,
            );
        }
        if ($sort->kind === SortKind::Map && $sort->element !== null && $sort->key !== null) {
            return sprintf(
                '(declare-datatypes ((%1$s 0)) (((mk_%1$s (%1$s_len Int) (%1$s_keys (Array Int %2$s)) (%1$s_pos (Array %2$s Int)) (%1$s_vals (Array %2$s %3$s))))))',
                $sort->smt,
                $sort->key->smt,
                $sort->element->smt,
            );
        }
        if ($sort->kind === SortKind::Union && $sort->union !== null) {
            $constructors = [];
            foreach ($sort->union->members as $position => $member) {
                $constructors[] = $member->hasPayload()
                    ? sprintf('(%s (%s %s))', $sort->union->constructorAt($position), $sort->union->accessorAt($position), $member->sort->smt)
                    : sprintf('(%s)', $sort->union->constructorAt($position));
            }

            return sprintf('(declare-datatypes ((%s 0)) ((%s)))', $sort->smt, implode(' ', $constructors));
        }
        if ($sort->kind === SortKind::Shape && $sort->shape !== null) {
            $fields = [];
            foreach (array_values($sort->shape->fields) as $position => $fieldSort) {
                $fields[] = sprintf('(%s %s)', $sort->shape->accessorAt($position), $fieldSort->smt);
            }

            return sprintf(
                '(declare-datatypes ((%s 0)) (((%s %s))))',
                $sort->smt,
                $sort->shape->constructorName(),
                implode(' ', $fields),
            );
        }

        throw new \LogicException('No datatype declaration for sort ' . $sort->smt);
    }

    /**
     * @param 'value'|'name' $function
     */
    private function enumFunction(EnumSort $enum, string $function): string
    {
        $isName = $function === 'name';
        $returns = $isName || $enum->backingType === 'string' ? Sort::string() : Sort::int();

        $literals = [];
        foreach ($enum->cases as $case => $backing) {
            $literals[(string) $case] = match (true) {
                $isName => Smt::stringLiteral((string) $case)->smt,
                is_int($backing) => Smt::int($backing)->smt,
                default => Smt::stringLiteral((string) $backing)->smt,
            };
        }

        $lastCase = array_key_last($literals);
        $body = $literals[$lastCase];
        unset($literals[$lastCase]);

        foreach (array_reverse($literals, true) as $case => $literal) {
            $body = sprintf('(ite (= e %s) %s %s)', $enum->constructorOf((string) $case), $literal, $body);
        }

        return sprintf(
            '(define-fun %s ((e %s)) %s %s)',
            $isName ? $enum->nameFunction() : $enum->valueFunction(),
            $enum->smtName,
            $returns->smt,
            $body,
        );
    }
}

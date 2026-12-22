<?php

declare(strict_types=1);

namespace PhpstanContracts\Rule;

use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Report\CostPrediction;
use PhpstanContracts\Report\CounterexampleFormatter;
use PhpstanContracts\Report\Finding;
use PhpstanContracts\Report\GroupOutcome;
use PhpstanContracts\Report\PlatformReport;
use PhpstanContracts\Report\TimingReport;
use PhpstanContracts\Report\UnknownExplainer;
use PhpstanContracts\Solver\MethodAnswer;
use PhpstanContracts\Solver\CheckRunner;
use PhpstanContracts\Solver\MethodSolver;
use PhpstanContracts\Solver\RunBudgetExhausted;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Solver\SymbolValueExtension;
use PhpstanContracts\Solver\SolverFailure;
use PhpstanContracts\Solver\SolverResult;
use PhpstanContracts\Solver\UnknownReason;
use PhpstanContracts\Solver\Verdict;
use PhpstanContracts\Translate\Dependencies;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\LoopBounds;
use PhpstanContracts\Translate\Obligation;
use PhpstanContracts\Translate\ObligationKind;
use PhpstanContracts\Translate\Platforms;
use PhpstanContracts\Translate\ProbePlanner;
use LogicException;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Proves the contracts of annotated methods with Z3 and reports a concrete
 * counterexample when a proof fails.
 *
 * @implements Rule<InClassMethodNode>
 */
final class VerifyContractRule implements Rule
{
    private const NO_TRACKING = 'This proof reads code from other files, and this version of PHPStan cannot re-analyse the file when they change: PHPStan 2.3 or later is needed.';

    private const BODILESS = 'Contracts on abstract and interface methods are not verified, and the methods that implement them do not inherit them: put the contract on each concrete method.';

    private const NO_PLATFORM = 'contracts.platforms sets linux, macos and windows to false, so there is no system to prove this method on. Set to true the systems the code runs on.';

    /**
     * The key of {@see SymbolValueExtension} for the set of systems the proofs cover.
     */
    private const PLATFORMS_KEY = 'platforms:targets';

    private readonly UnknownExplainer $explainer;

    private readonly PlatformReport $report;

    /**
     * The problem with the numbers of the PHP that runs PHPStan, if any (see {@see HostNumbers}).
     */
    private readonly ?string $hostProblem;

    public function __construct(
        private readonly ContractReader $contracts,
        private readonly PlatformProofs $proofs,
        private readonly ScriptRenderer $renderer,
        private readonly CheckRunner $z3,
        private readonly MethodSolver $solver,
        private readonly CounterexampleFormatter $formatter,
        private readonly TimingReport $timingReport,
        private readonly int $timeoutMs,
        private readonly Lookups $lookups,
        private readonly Platforms $platforms,
        private readonly int $methodBudgetMs,
        int $loopUnroll = 10,
        int $maxLoopUnroll = 100,
        private readonly bool $costWarnings = false,
        private readonly ?int $parallelism = null,
    ) {
        // The translation uses these two numbers; they are checked here, where the other settings of the rule are.
        LoopBounds::validateLimits($loopUnroll, $maxLoopUnroll);
        $this->explainer = new UnknownExplainer();
        $this->report = new PlatformReport($platforms);
        $this->hostProblem = HostNumbers::problem(PHP_INT_SIZE, PHP_FLOAT_DIG, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN);
    }

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $method = $node->getOriginalNode();
        $tracker = self::tracker($scope);

        // What was read outside a proof, by another rule using the same services, is not this proof's.
        $this->lookups->drain();
        try {
            $errors = $this->verify($node, $scope);
        } finally {
            // On every path, so that a rejection caused by another file goes away once that file is fixed.
            $dependencies = $this->lookups->drain();
            if ($tracker !== null) {
                $this->declare($dependencies, $tracker, $scope->getFile());
            }
        }

        if ($tracker === null && $dependencies->filesOtherThan($scope->getFile()) !== []) {
            return [$this->error(self::NO_TRACKING, 'contracts.unsupported', $method->getStartLine())];
        }

        return $errors;
    }

    /**
     * PHPStan declares the scope a DependencyTracker from 2.3 on, but an older PHPStan, such as a
     * global phar that ignores the Composer constraint, can still load the extension.
     */
    private static function tracker(object $scope): ?DependencyTracker
    {
        return $scope instanceof DependencyTracker ? $scope : null;
    }

    /**
     * PHPStan re-analyses a file when the signatures it uses change, not when a body, a
     * private constant or an enum case attribute of another file does: each file the proof
     * read is declared, and each name it looked up, since creating it can change what a
     * name means.
     */
    private function declare(Dependencies $dependencies, DependencyTracker $scope, string $analysedFile): void
    {
        foreach ($dependencies->filesOtherThan($analysedFile) as $file) {
            $scope->trackFileDependency($file);
        }
        foreach ($dependencies->missingClasses as $className) {
            $scope->trackClassDependency($className);
        }
        foreach ($dependencies->symbols as $symbol) {
            $scope->trackValueDependency(SymbolValueExtension::class, $symbol);
        }
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function verify(InClassMethodNode $node, Scope $scope): array
    {
        $method = $node->getOriginalNode();
        $platforms = $this->platforms->targets();

        try {
            $contract = $this->contracts->read($method);
            if ($contract->isEmpty()) {
                return [];
            }
            // On every path from here: the result of a method with a contract depends on the systems the proofs cover.
            self::tracker($scope)?->trackValueDependency(SymbolValueExtension::class, self::PLATFORMS_KEY);
            if ($this->hostProblem !== null) {
                return [$this->error(HostNumbers::message($this->hostProblem, PHP_INT_SIZE), 'contracts.unsupported', $method->getStartLine())];
            }
            if ($this->platforms->targets() === []) {
                return [$this->error(self::NO_PLATFORM, 'contracts.unsupported', $method->getStartLine())];
            }
            if ($method->stmts === null) {
                return [$this->error(self::BODILESS, 'contracts.unsupported', $method->getStartLine())];
            }

            // One proof for each group of platforms that share a script; a method that reads no platform value has one.
            $proofs = $this->proofs->encode($node, $scope, $contract, $platforms);
            if ($proofs->everyPlatformExcluded !== null) {
                return [$this->error($proofs->everyPlatformExcluded, 'contracts.contradictoryRequires', $method->getStartLine())];
            }

            /** @var array<int, CostPrediction> $predictions by group */
            $predictions = [];
            // The total and the first encoding in one value, so that no PHPStan version has to correlate two variables.
            $cost = null;
            foreach ($proofs->groups as $index => $group) {
                if ($group->encoding === null) {
                    continue;
                }
                $predictions[$index] = CostPrediction::of($group->encoding, $this->renderer->checkCount($group->encoding), $this->timeoutMs, $this->methodBudgetMs, $this->parallelism);
                $cost = $cost === null ? [$predictions[$index], $group->encoding] : [$cost[0]->plus($predictions[$index], $this->methodBudgetMs), $cost[1]];
            }
            $label = ($scope->getClassReflection()?->getName() ?? '') . '::' . $method->name->toString();

            // contracts.methodBudgetMs is the time of the method: its groups share it, in canonical order.
            $budget = $this->solver->budget();
            /** @var array<int, MethodAnswer|GroupOutcome> $answers by group */
            $answers = [];
            // Whether each proof holds for lists of any length, so that the cost of the unrolled one does not matter.
            $anyLength = $cost !== null;
            foreach ($proofs->groups as $index => $group) {
                if ($group->encoding === null) {
                    $rejection = $group->rejection ?? throw new LogicException('A group of platforms has an encoding or a refusal.');
                    $answers[$index] = GroupOutcome::rejected($group->platforms, $rejection->getMessage(), $rejection->identifier, $rejection->errorLine, $rejection->offersPlatformHint);
                    continue;
                }
                try {
                    $started = hrtime(true);
                    $covered = $group->encoding->anyLength !== null && $this->solver->proves($group->encoding->anyLength, $budget);
                    $anyLengthMs = $group->encoding->anyLength === null ? 0 : intdiv(hrtime(true) - $started, 1_000_000);
                    $anyLength = $anyLength && $covered;
                    $answers[$index] = ($covered ? $this->everyCheckHolds($group->encoding) : $this->solver->solve($group->encoding, $budget))->withAnyLengthMs($anyLengthMs);
                } catch (RunBudgetExhausted $exhausted) {
                    $this->timingReport->append($label, $scope->getFile(), $predictions[$index], null, 'runExhausted', $group->platforms, $platforms);
                    $answers[$index] = GroupOutcome::runBudget($group->platforms, $this->runBudgetMessage($exhausted, $predictions[$index]), $method->getStartLine());
                } catch (SolverFailure $failure) {
                    $answers[$index] = GroupOutcome::solverFailure($group->platforms, $failure->getMessage(), $method->getStartLine());
                }
            }
            $costly = $this->costWarnings && !$anyLength && $cost !== null && $cost[0]->isCostly()
                ? [$this->error($this->explainer->costly($cost[0], $cost[1]), 'contracts.costly', $method->getStartLine())]
                : [];
        } catch (VerificationRejected $rejected) {
            return $this->report->errors([GroupOutcome::rejected($platforms, $rejected->getMessage(), $rejected->identifier, $rejected->errorLine, $rejected->offersPlatformHint)]);
        }

        $outcomes = [];
        foreach ($proofs->groups as $index => $group) {
            $answer = $answers[$index];
            if ($answer instanceof GroupOutcome) {
                $outcomes[] = $answer;
                continue;
            }
            $encoding = $group->encoding ?? throw new LogicException('A solved group of platforms has an encoding.');
            $this->timingReport->append($label, $scope->getFile(), $predictions[$index], $answer, match (true) {
                $this->methodBudgetMs === 0 => 'unlimited',
                $answer->budgetExhausted || $answer->notTried() > 0 => 'exhausted',
                default => 'within',
            }, $group->platforms, $platforms);
            $outcomes[] = GroupOutcome::checked($group->platforms, $this->interpret($encoding, $answer, $predictions[$index], $method->getStartLine()));
        }

        return [...$costly, ...$this->report->errors($outcomes)];
    }

    /**
     * The answer to the unrolled checks of a method that is proven for lists of any length: the assumptions can hold,
     * and what holds for every list holds for the lists that the unrolling covers.
     */
    private function everyCheckHolds(Encoding $encoding): MethodAnswer
    {
        return new MethodAnswer([
            new SolverResult(Verdict::Sat, []),
            ...array_fill(0, $this->renderer->checkCount($encoding) - 1, new SolverResult(Verdict::Unsat, [])),
        ]);
    }

    /**
     * What the answer says about each check of the method, in the order the checks are reported. The
     * checks that hold are findings too: a report that compares platforms needs to know which ones prove
     * a check.
     *
     * @return list<Finding>
     */

    private function interpret(Encoding $encoding, MethodAnswer $answer, CostPrediction $prediction, int $methodLine): array
    {
        $results = $answer->results;
        $undecidedLengths = $answer->undecidedLengths;
        $forecast = $this->explainer->forecast($prediction, $answer->notTried());
        $cursor = 0;
        $findings = [];

        $assumptions = $results[$cursor++]->verdict;
        if ($assumptions === Verdict::Unsat) {
            return [Finding::contradictory($methodLine)];
        }
        if ($assumptions === Verdict::Unknown) {
            $findings[] = Finding::unknown(
                'contracts.unknown',
                $methodLine,
                'The satisfiability of the parameter types and #[Requires].',
                $this->unknownMessage($results[0], 'the satisfiability of the parameter types and #[Requires], so every proof of this method may be vacuous'),
            );
        }

        $reported = $this->reportedCopies($encoding, $results, $cursor);
        foreach ($encoding->obligations as $position => $obligation) {
            $check = $cursor++;
            $result = $results[$check];
            $description = $this->inIteration($this->describeObligation($obligation, $encoding->anyLength !== null), $obligation, $encoding);
            $identifier = 'contracts.' . $obligation->kind->value;
            if ($reported[$position] !== true) {
                // A copy that is not reported says nothing unless it holds: a failure of it is hidden behind the reported copy.
                if ($result->verdict === Verdict::Unsat) {
                    $findings[] = Finding::proven($identifier, $obligation->line, $description);
                }
                continue;
            }

            $findings[] = match ($result->verdict) {
                Verdict::Sat => Finding::refuted($identifier, $obligation->line, $description, $this->counterexample($encoding, $check, $result, false, $this->isBeyondShortLists($obligation))),
                Verdict::Unknown => Finding::unknown($identifier, $obligation->line, $description, $this->undecided($encoding, $this->claimOf($obligation), $result, $forecast, $undecidedLengths[$check] ?? [])),
                Verdict::Unsat => Finding::proven($identifier, $obligation->line, $description),
            };
        }

        foreach ($encoding->ensures as $ensures) {
            $check = $cursor++;
            $result = $results[$check];
            $description = sprintf('Postcondition #[Ensures(\'%s\')] can be violated.', $ensures->source);

            $findings[] = match ($result->verdict) {
                Verdict::Sat => Finding::refuted('contracts.ensuresViolated', $ensures->line, $description, $this->counterexample($encoding, $check, $result, true)),
                Verdict::Unknown => Finding::unknown('contracts.ensuresViolated', $ensures->line, $description, $this->undecided($encoding, sprintf('#[Ensures(\'%s\')]', $ensures->source), $result, $forecast, $undecidedLengths[$check] ?? [])),
                Verdict::Unsat => Finding::proven('contracts.ensuresViolated', $ensures->line, $description),
            };
        }

        foreach ($encoding->throwsChecks as $throws) {
            $check = $cursor++;
            $result = $results[$check];
            $declaration = sprintf('#[Throws(%s::class, when: \'%s\')]', $throws->class, $throws->when);
            $description = sprintf('%s is violated: the method can return although the condition holds.', $declaration);

            $findings[] = match ($result->verdict) {
                Verdict::Sat => Finding::refuted('contracts.throwsViolated', $throws->line, $description, $this->counterexample($encoding, $check, $result, true)),
                Verdict::Unknown => Finding::unknown('contracts.throwsViolated', $throws->line, $description, $this->undecided($encoding, $declaration, $result, $forecast, $undecidedLengths[$check] ?? [])),
                Verdict::Unsat => Finding::proven('contracts.throwsViolated', $throws->line, $description),
            };
        }

        $returnTypeCheck = $encoding->returnTypeCheck;
        if ($returnTypeCheck !== null) {
            $check = $cursor++;
            $result = $results[$check];
            $identifier = 'contracts.' . $returnTypeCheck->kind->value;
            $description = $this->describeObligation($returnTypeCheck);

            $findings[] = match ($result->verdict) {
                Verdict::Sat => Finding::refuted($identifier, $returnTypeCheck->line, $description, $this->counterexample($encoding, $check, $result, true)),
                Verdict::Unknown => Finding::unknown($identifier, $returnTypeCheck->line, $description, $this->undecided($encoding, $this->claimOf($returnTypeCheck), $result, $forecast, $undecidedLengths[$check] ?? [])),
                Verdict::Unsat => Finding::proven($identifier, $returnTypeCheck->line, $description),
            };
        }

        return $findings;
    }

    /**
     * Z3 picks the length of a list freely, and a counterexample that needs one element can come
     * back with thousands. When the model holds a list too long to print, the check is asked
     * again with every probed list kept to {@see ProbePlanner::MAX_ELEMENTS} elements: that model
     * satisfies everything the first one did, so it is as genuine, and it can be printed in full.
     * If the second question is not answered with a model, the long form is kept.
     */
    private function counterexample(Encoding $encoding, int $check, SolverResult $result, bool $withResult, bool $keepLongForm = false): string
    {
        $text = $this->formatter->format($encoding, $result->values, $withResult);
        if ($keepLongForm || !$this->formatter->isTruncated($text)) {
            return $text;
        }

        try {
            $bounded = $this->z3->run($this->renderer->renderBoundedCheck($encoding, $check, ProbePlanner::MAX_ELEMENTS), 1)[0];
        } catch (SolverFailure) {
            return $text;
        }

        return $bounded->verdict === Verdict::Sat ? $this->formatter->format($encoding, $bounded->values, $withResult) : $text;
    }

    private function describeObligation(Obligation $obligation, bool $anyLengthTried = false): string
    {
        [$callee, $through] = $this->callsOf($obligation);
        $description = match ($obligation->kind) {
            ObligationKind::Overflow => sprintf('Possible integer overflow: `%s` can leave the PHP int range.', $obligation->expression),
            ObligationKind::DivisionByZero => sprintf('Possible division by zero in `%s`.', $obligation->expression),
            ObligationKind::UnhandledMatch => 'This match expression can throw UnhandledMatchError.',
            ObligationKind::MissingReturn => 'Not every code path returns a value.',
            ObligationKind::InvalidEnumValue => sprintf('`%s` can throw ValueError: the value may not be a backing value of the enum. Use tryFrom() for untrusted input.', $obligation->expression),
            ObligationKind::InvalidCast => sprintf('`%s` loses the value for NaN, infinities and values outside the int range: PHP 8.3 and 8.4 wrap it or return 0, and PHP 8.5 also raises a warning.', $obligation->expression),
            ObligationKind::InexactQuotient => sprintf('`%s` can be off by one or more: PHP divides two ints as floats, which is only exact enough while both are between -2 ** 53 and 2 ** 53. Bound them, or use intdiv().', $obligation->expression),
            ObligationKind::ReturnType => sprintf('The returned value can violate the declared return type `%s`.', $obligation->expression),
            ObligationKind::RequiresViolated => sprintf('The call to %s can violate its precondition #[Requires(\'%s\')].', $callee ?? 'the method', $obligation->expression),
            ObligationKind::UndefinedKey => sprintf(
                '`%s` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `%s` or `isset(%s)`, or state the range with #[Requires].',
                $obligation->expression,
                $obligation->guard ?? 'count($list) > $index',
                $obligation->expression,
            ),
            ObligationKind::LoopBound => $this->describeLoopBound($obligation, $anyLengthTried),
            ObligationKind::IntKey => $obligation->guard ?? sprintf(
                '`%s` can use a key that PHP converts to an int, such as \'0\': the array would then have an int key, not only string keys. Declare the key non-decimal-int-string, check it with `!is_numeric()`, or use literal keys.',
                $obligation->expression,
            ),
            ObligationKind::UnexpectedThrow => $obligation->allowedWhere === null
                ? sprintf('`%s` can be reached where no #[Throws] allows it.', $obligation->expression)
                : sprintf('`%s` can be reached where the #[Throws] declarations do not allow it: they allow it only where %s.', $obligation->expression, $obligation->allowedWhere),
        };

        return $through === null ? $description : sprintf('%s, in the call to %s.', substr($description, 0, -1), $through);
    }

    /**
     * Which obligations are reported. Each iteration of a loop has its own copy of every
     * obligation of the body, and the copies of one location are reported once: the first one
     * Z3 refutes, which is the earliest iteration that can fail (each copy is checked assuming
     * the earlier ones), or else one that Z3 could not decide. Reporting one copy cannot hide a
     * failure: the method already fails.
     *
     * @param list<SolverResult> $results
     * @param int $first the check number of the first obligation
     * @return list<bool> by position in the obligations of the encoding
     */
    private function reportedCopies(Encoding $encoding, array $results, int $first): array
    {
        /** @var array<string, array{int|null, int|null}> $chosen the refuted and the undecided copy of each group */
        $chosen = [];
        foreach ($encoding->obligations as $position => $obligation) {
            if ($obligation->iterations === []) {
                continue;
            }
            $key = $obligation->groupKey();
            $chosen[$key] ??= [null, null];
            $verdict = $results[$first + $position]->verdict;
            if ($verdict === Verdict::Sat) {
                $chosen[$key][0] ??= $position;
            } elseif ($verdict === Verdict::Unknown) {
                $chosen[$key][1] ??= $position;
            }
        }

        $reported = [];
        foreach ($encoding->obligations as $position => $obligation) {
            $reported[] = $obligation->iterations === []
                || $position === ($chosen[$obligation->groupKey()][0] ?? $chosen[$obligation->groupKey()][1]);
        }

        return $reported;
    }

    /**
     * Where in a loop the reported copy of an obligation failed: `in iteration 3 (key 2) of the
     * foreach at line 12`, the innermost loop first.
     */
    private function inIteration(string $description, Obligation $obligation, Encoding $encoding): string
    {
        // A loop bound is about the list, not about an iteration.
        if ($obligation->iterations === [] || $obligation->kind === ObligationKind::LoopBound) {
            return $description;
        }

        $where = array_map(
            static fn (array $iteration): string => $iteration[0] < 0
                ? sprintf('at the key %d of the all() or count_if() at line %d', $iteration[1], -$iteration[0])
                : ($encoding->isMapLoop($iteration[0])
                    // The key of a map is not known from the iteration: the counterexample shows the map.
                    ? sprintf('in iteration %d of the foreach at line %d', $iteration[1] + 1, $iteration[0])
                    : sprintf('in iteration %d (key %d) of the foreach at line %d', $iteration[1] + 1, $iteration[1], $iteration[0])),
            array_reverse($obligation->iterations),
        );

        return sprintf('%s, %s.', substr($description, 0, -1), implode(', ', $where));
    }

    private function describeLoopBound(Obligation $obligation, bool $anyLengthTried): string
    {
        $loop = $obligation->loop ?? throw new LogicException('A loop bound obligation describes its loop.');

        $what = $loop->function === null ? 'unrolls this foreach up to %d iterations' : sprintf('expands %s() over the first %%d keys of the list', $loop->function);
        $unrolled = $loop->origin === null
            ? sprintf('The proof ' . $what . ', and %s can have more.', $loop->iterations, $loop->subject)
            : sprintf('The proof ' . $what . ', the bound of #[Requires(\'%s\')], and %s can have more.', $loop->iterations, $loop->origin, $loop->subject);

        if ($loop->nameable) {
            $example = sprintf('#[Requires(\'count(%s) <= %d\')]', $loop->subject, $loop->origin === null ? 50 : $loop->iterations);
            $way = $loop->origin === null
                ? sprintf('If the real maximum is known, add %s; otherwise raise contracts.loopUnroll.', $example)
                : sprintf('If the real maximum is known, add %s, or raise the bound of the #[Requires] above.', $example);
        } else {
            $way = $loop->origin === null
                ? 'If the real maximum is known, bound the list it is built from with #[Requires]; otherwise raise contracts.loopUnroll.'
                : 'If the real maximum is known, bound the list it is built from with #[Requires], or raise the bound of the #[Requires] above.';
        }

        // Null for a list that a #[Requires] bounds: no proof for any length is tried for such a loop.
        $tried = !$anyLengthTried || $loop->carried === null ? '' : sprintf(
            ' The proof for a list of any length failed. It takes one iteration on its own%s.',
            $loop->carried === [] ? '' : sprintf(', and knows only the type of %s when it starts', self::enumerate($loop->carried)),
        );

        return sprintf('%s This is a limit of the proof, not a bug in the code. %s%s', $unrolled, $way, $tried);
    }

    /**
     * @param non-empty-list<string> $variables
     */
    private static function enumerate(array $variables): string
    {
        $names = array_map(static fn (string $name): string => '$' . $name, $variables);
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . ' and ' . $last;
    }

    /**
     * A list that must exceed the loop bound cannot be shortened to ten elements when asking for
     * a counterexample that can be printed in full.
     */
    private function isBeyondShortLists(Obligation $obligation): bool
    {
        return $obligation->kind === ObligationKind::LoopBound
            && $obligation->loop !== null
            && $obligation->loop->iterations >= ProbePlanner::MAX_ELEMENTS;
    }

    private function claimOf(Obligation $obligation): string
    {
        [$callee, $through] = $this->callsOf($obligation);
        $claim = match ($obligation->kind) {
            ObligationKind::RequiresViolated => sprintf('the precondition #[Requires(\'%s\')] of %s', $obligation->expression, $callee ?? 'the method'),
            ObligationKind::UnexpectedThrow => sprintf('no unexpected `%s`', $obligation->expression),
            ObligationKind::Overflow => sprintf('no integer overflow in `%s`', $obligation->expression),
            ObligationKind::DivisionByZero => sprintf('no division by zero in `%s`', $obligation->expression),
            ObligationKind::UnhandledMatch => 'match exhaustiveness',
            ObligationKind::MissingReturn => 'a return on every path',
            ObligationKind::InvalidEnumValue => sprintf('a valid backing value in `%s`', $obligation->expression),
            ObligationKind::InvalidCast => sprintf('a representable value in `%s`', $obligation->expression),
            ObligationKind::InexactQuotient => sprintf('operands within 2 ** 53 in `%s`', $obligation->expression),
            ObligationKind::ReturnType => sprintf('the return type `%s`', $obligation->expression),
            ObligationKind::UndefinedKey => sprintf('an existing key in `%s`', $obligation->expression),
            ObligationKind::LoopBound => sprintf('the loop bound `%s`', $obligation->expression),
            ObligationKind::IntKey => sprintf('string keys only in `%s`', $obligation->expression),
        };

        return $through === null ? $claim : sprintf('%s, in the call to %s', $claim, $through);
    }

    /**
     * The method whose precondition is checked, and the chain of calls that leads to
     * the obligation from the line where it is reported: `B(), through C()` when the
     * verified method calls B(), which calls C().
     *
     * @return array{string|null, string|null}
     */
    private function callsOf(Obligation $obligation): array
    {
        $calls = $obligation->calls;
        $callee = $obligation->kind === ObligationKind::RequiresViolated ? array_pop($calls) : null;

        return [$callee, $calls === [] ? null : implode(', through ', $calls)];
    }

    /**
     * @param list<int|string> $undecidedLengths the cases of the split by length that were not decided: lengths, and the description of the shared case of the longest lengths and of the case outside the bound
     */
    private function undecided(Encoding $encoding, string $claim, SolverResult $result, string $forecast, array $undecidedLengths = []): string
    {
        $message = $this->unknownMessage($result, $claim);
        $cost = $this->explainer->explain($encoding, $undecidedLengths);
        if ($cost === '' && $result->reason === null) {
            // Z3 gave up at the limit of one check: the way out is more time for each check, which the budget of the method does not give.
            $cost = sprintf('Try a longer contracts.timeoutMs, the time Z3 has for each check (%d ms now).', $this->timeoutMs);
        }

        return implode(' ', array_filter([$message, $cost, $forecast], static fn (string $part): bool => $part !== ''));
    }

    /**
     * Why the check is not proven. Z3 giving up at its limit, the budget of the method that ran out
     * before the check was tried in full, and an earlier run that left it undecided are three different
     * facts, each with its own way out.
     */
    private function unknownMessage(SolverResult $result, string $claim): string
    {
        return match ($result->reason) {
            UnknownReason::Budget => sprintf(
                'Not proven: the time budget of this method (contracts.methodBudgetMs, %d ms) ran out before Z3 decided %s. Raise contracts.methodBudgetMs, or set it to 0 for no limit.',
                $this->methodBudgetMs,
                $claim,
            ),
            UnknownReason::RunBudget => sprintf(
                'Not proven: the solver budget of this run (contracts.runBudgetMs) ran out before Z3 decided %s. Raise contracts.runBudgetMs, or set it to 0 for no limit.',
                $claim,
            ),
            UnknownReason::Remembered => sprintf(
                'Not proven: an earlier run, with the same limits (contracts.timeoutMs %d ms, contracts.methodBudgetMs %d ms), left %s undecided, so Z3 was not asked again. To try again, clear the cache directory (contracts.cacheDirectory) or change one of these limits.',
                $this->timeoutMs,
                $this->methodBudgetMs,
                $claim,
            ),
            null => sprintf('Not proven: Z3 answered "unknown" within its limit of %d ms for %s.', $this->timeoutMs, $claim),
        };
    }

    private function runBudgetMessage(RunBudgetExhausted $exhausted, CostPrediction $prediction): string
    {
        return sprintf(
            'Not verified: the solver budget of this run is exhausted (contracts.runBudgetMs is %d ms), so Z3 was not asked about this method. Raise contracts.runBudgetMs, or set it to 0 for no limit. The next run starts again with a fresh budget. %s',
            $exhausted->limitMs,
            $this->explainer->forecast($prediction, $prediction->checks),
        );
    }

    private function error(string $message, string $identifier, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier($identifier)->line($line)->build();
    }
}

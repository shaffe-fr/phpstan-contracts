<?php

declare(strict_types=1);

namespace PhpstanContracts\Solver;

use InvalidArgumentException;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\Obligation;

/**
 * Asks Z3 every check of one method, within the wall-clock budget of the method.
 *
 * The strategy is the main run, then, for a script with a loop, one retry of each check that is
 * still `unknown` and the split of that check by the length of the iterated list, see {@see CaseSplit}.
 * Only `sat` and `unsat` are ever read as an answer. A check that was not tried, because the budget
 * ran out, is `unknown` with the reason {@see UnknownReason::Budget}, or {@see UnknownReason::RunBudget} when
 * the run budget was spent, and
 * so is a check that an earlier run left undecided, with the reason {@see UnknownReason::Remembered}.
 *
 * A check that stayed `unknown` after the whole strategy is remembered, see {@see ProofCache}. One
 * that was cut by a budget is not: it was not tried in full, and the next run, which skips what is
 * remembered and starts with a fresh budget, goes further down the list of the checks left.
 */
final class MethodSolver
{
    private const MAXIMUM_BUDGET_MS = 86_400_000;

    /** The part of the budget of a method that the proof for lists of any length can take, as a divisor. */
    private const ANY_LENGTH_SHARE = 12;

    public function __construct(
        private readonly CheckRunner $runner,
        private readonly ScriptRenderer $renderer,
        private readonly Clock $clock = new SystemClock(),
        private readonly int $methodBudgetMs = 60_000,
        private readonly bool $rememberUndecided = true,
    ) {
        if ($methodBudgetMs < 0 || $methodBudgetMs > self::MAXIMUM_BUDGET_MS) {
            throw new InvalidArgumentException(sprintf('The method budget must be between 0 (no limit) and %d milliseconds, %d given.', self::MAXIMUM_BUDGET_MS, $methodBudgetMs));
        }
    }

    /**
     * A budget of `contracts.methodBudgetMs` that starts now, for a method whose proof is several scripts:
     * one for each group of platforms, all of them within the time of the one method.
     */
    public function budget(): MethodBudget
    {
        return new MethodBudget($this->clock, $this->methodBudgetMs);
    }

    /**
     * @param MethodBudget|null $budget the budget of the method, shared by the scripts of its groups of platforms; a new one when null
     * @throws SolverFailure a genuine failure of the solver
     * @throws RunBudgetExhausted when the run budget was spent before the first question
     */
    public function solve(Encoding $encoding, ?MethodBudget $budget = null): MethodAnswer
    {
        $budget ??= $this->budget();
        $checkCount = $this->renderer->checkCount($encoding);

        // A warm proof cache answers the whole method from the script of the main run alone: the
        // memory of undecided checks is only read when it is cold, as rendering and looking up
        // every single check costs as much again as the method has checks. Only a script whose
        // every check was settled is ever stored, so an answer from there needs no retry.
        $fullScript = null;
        if ($this->runner->cacheEnabled()) {
            $started = $this->clock->nowMs();
            $fullScript = $this->renderer->render($encoding);
            $cached = $this->runner->cached($fullScript, $checkCount);
            if ($cached !== null) {
                return new MethodAnswer($cached, [], $this->clock->nowMs() - $started, 0, 0, $budget->isExhausted());
            }
        }

        /** @var array<int, string> $scripts the script of each check alone, the key of what is remembered about it */
        $scripts = [];
        $skipped = [];
        if ($this->rememberUndecided && $this->runner->cacheEnabled()) {
            $scripts = $this->renderer->renderAllSingleChecks($encoding);
            foreach ($scripts as $check => $singleScript) {
                if ($this->runner->isRemembered($singleScript, $this->methodBudgetMs)) {
                    $skipped[] = $check;
                }
            }
        }

        $started = $this->clock->nowMs();
        $results = count($skipped) === $checkCount
            ? array_fill(0, $checkCount, new SolverResult(Verdict::Unknown, [], UnknownReason::Remembered))
            : $this->runner->run($skipped === [] && $fullScript !== null ? $fullScript : $this->renderer->render($encoding, $skipped), $checkCount, $budget->deadlineMs(), $skipped);
        $timings = ['main' => $this->clock->nowMs() - $started, 'retry' => 0, 'split' => 0];

        $undecidedLengths = [];
        /** @var array<int, true> $settled the checks that were tried in full and are still `unknown` */
        $settled = [];
        if ($encoding->needsSolverFallback) {
            [$results, $undecidedLengths, $settled] = $this->retryUndecided($encoding, $results, $budget, $timings);
        } else {
            foreach ($results as $check => $result) {
                if ($result->verdict === Verdict::Unknown && $result->reason === null) {
                    $settled[$check] = true;
                }
            }
        }

        if ($this->rememberUndecided && $this->runner->cacheEnabled()) {
            foreach ($settled as $check => $unused) {
                if ($results[$check]->verdict === Verdict::Unknown && $results[$check]->reason === null) {
                    $this->runner->remember($scripts[$check] ?? $this->renderer->renderSingleCheck($encoding, $check), $this->methodBudgetMs);
                }
            }
        }

        return new MethodAnswer($results, $undecidedLengths, $timings['main'], $timings['retry'], $timings['split'], $budget->isExhausted());
    }

    /**
     * Whether Z3 proves every check of an encoding whose models are not runs of the method (see
     * {@see Encoding::$anyLength}): the assumptions can hold, and each check is `unsat`. Any other answer is no, and says
     * nothing about the method.
     *
     * It takes at most a twelfth of the budget of the method (5 s of the default 60 s), so that the unrolled proof, which
     * gives the diagnostics, keeps the rest: one iteration is a small script, and the proofs measured take a second or less. An attempt that failed for another reason than a budget is remembered, and not made again.
     */
    public function proves(Encoding $encoding, MethodBudget $budget): bool
    {
        $checkCount = $this->renderer->checkCount($encoding);
        $script = $this->renderer->render($encoding);
        $remembers = $this->rememberUndecided && $this->runner->cacheEnabled();
        try {
            $results = $this->runner->cacheEnabled() ? $this->runner->cached($script, $checkCount) : null;
            if ($results === null) {
                if ($remembers && $this->runner->isRemembered($script, $this->methodBudgetMs)) {
                    return false;
                }
                $deadline = $budget->deadlineOfPart(intdiv($this->methodBudgetMs, self::ANY_LENGTH_SHARE));
                $results = $this->runner->run($script, $checkCount, $deadline);
                $results = $this->retryWhileProvable($encoding, $results, $deadline);
            }
        } catch (RunBudgetExhausted | SolverFailure) {
            // The unrolled proof meets the same problem, and reports it.
            return false;
        }

        $proven = self::allProven($results, []);
        if (!$proven && $remembers && array_filter($results, static fn (SolverResult $result): bool => $result->reason !== null) === []) {
            $this->runner->remember($script, $this->methodBudgetMs);
        }

        return $proven;
    }

    /**
     * Asks again, alone, the checks left `unknown`, as long as the whole can still be proven.
     *
     * @param list<SolverResult> $results
     * @return list<SolverResult>
     */
    private function retryWhileProvable(Encoding $encoding, array $results, ?int $deadlineMs): array
    {
        $undecided = array_keys(array_filter($results, static fn (SolverResult $result): bool => $result->verdict === Verdict::Unknown));
        if (!self::allProven($results, $undecided)) {
            return $results;
        }
        foreach ($undecided as $check) {
            if ($results[$check]->reason !== null) {
                break;
            }
            $results[$check] = $this->runner->run($this->renderer->renderSingleCheck($encoding, $check), 1, $deadlineMs)[0];
            if (!self::allProven([$check === 0 ? 0 : 1 => $results[$check]], [])) {
                break;
            }
        }

        return array_values($results);
    }

    /**
     * Whether the check 0, the assumptions, is `sat`, and every other one `unsat`, but for `$ignored`.
     *
     * @param array<int, SolverResult> $results
     * @param list<int> $ignored
     */
    private static function allProven(array $results, array $ignored): bool
    {
        foreach ($results as $check => $result) {
            if ($result->verdict !== ($check === 0 ? Verdict::Sat : Verdict::Unsat) && !in_array($check, $ignored, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Asks again, alone and with Z3's default options, every check of a loop script that came
     * back `unknown`: the option of the main script suits most checks, and a few are decided
     * only by the default solver. The new answer replaces `unknown`; if the retry fails or is
     * `unknown` too, the first answer stays, and `unknown` is never read as a proof.
     *
     * A check that the retry leaves `unknown` is asked once more, once per length of the list that
     * drives the unrolling, the longest lengths of a large bound sharing one case. That is the same
     * question cut into a partition, so its answer replaces `unknown` too, and the lengths that it
     * could not decide are kept for the message.
     *
     * The budget of the method is looked at before the retry and the split of each check, and
     * each of them gets no more than what is left.
     *
     * A copy of a loop obligation is not asked again once an earlier copy of the same obligation
     * (see {@see Obligation::groupKey()}) is `sat`: only the earliest refuted copy is reported, so
     * no answer of the later one could change what is reported. It stays `unknown`, and is not
     * remembered, since it was not tried in full.
     *
     * @param list<SolverResult> $results
     * @param array{main: int, retry: int, split: int} $timings the measured milliseconds, to which the time of the retries and of the splits is added
     * @return array{list<SolverResult>, array<int, list<int|string>>, array<int, true>} the results, by check number the cases of the split that were not decided, and the checks left `unknown` by the whole strategy
     */
    private function retryUndecided(Encoding $encoding, array $results, MethodBudget $budget, array &$timings): array
    {
        $undecided = [];
        $settled = [];
        $split = $encoding->splitLength();
        $cases = $split === null ? null : CaseSplit::cases($split[0], $split[1]);
        /** @var array<string, true> $refutedGroups the loop obligations of which a copy before the current check is `sat` */
        $refutedGroups = [];
        foreach ($results as $check => $result) {
            // The checks before this one have their final answer.
            $previousGroup = self::loopGroup($encoding, $check - 1);
            if ($previousGroup !== null && $results[$check - 1]->verdict === Verdict::Sat) {
                $refutedGroups[$previousGroup] = true;
            }
            if ($result->verdict !== Verdict::Unknown || $result->reason !== null) {
                continue;
            }
            $group = self::loopGroup($encoding, $check);
            if ($group !== null && isset($refutedGroups[$group])) {
                continue;
            }
            $notTried = new SolverResult(Verdict::Unknown, [], UnknownReason::Budget);
            if ($budget->isExhausted()) {
                $results[$check] = $notTried;
                continue;
            }
            try {
                $single = $this->renderer->renderSingleCheck($encoding, $check);
                $started = $this->clock->nowMs();
                try {
                    $results[$check] = $this->runner->run($single, 1, $budget->deadlineMs())[0];
                } finally {
                    $timings['retry'] += $this->clock->nowMs() - $started;
                }
                if ($results[$check]->verdict !== Verdict::Unknown || $results[$check]->reason !== null) {
                    continue;
                }
                // The satisfiability of the assumptions is not about the body, so the length of an
                // iterated list is not part of its script.
                if ($cases === null || $check === 0) {
                    $settled[$check] = true;
                    continue;
                }
                if ($budget->isExhausted()) {
                    $results[$check] = $notTried;
                    continue;
                }
                $started = $this->clock->nowMs();
                try {
                    $outcome = $this->runner->runSplit(
                        $single,
                        $cases,
                        array_map(fn ($case): string => $this->renderer->renderSingleCheck($encoding, $check, $case), $cases),
                        $budget->deadlineMs(),
                    );
                } finally {
                    $timings['split'] += $this->clock->nowMs() - $started;
                }
            } catch (RunBudgetExhausted) {
                $results[$check] = new SolverResult(Verdict::Unknown, [], UnknownReason::RunBudget);
                continue;
            } catch (SolverFailure) {
                continue;
            }
            $results[$check] = $outcome->result;
            if ($outcome->undecided !== []) {
                $undecided[$check] = $outcome->undecided;
            }
            if ($outcome->result->verdict === Verdict::Unknown && $outcome->result->reason === null) {
                $settled[$check] = true;
            }
        }

        return [$results, $undecided, $settled];
    }

    /**
     * What the copies of the loop obligation behind a check have in common, or null when the check
     * is not a copy of an obligation in a loop. Check 0 is the satisfiability of the assumptions, so
     * the check n is the obligation n - 1.
     */
    private static function loopGroup(Encoding $encoding, int $check): ?string
    {
        $obligation = $check >= 1 ? ($encoding->obligations[$check - 1] ?? null) : null;

        return $obligation === null || $obligation->iterations === [] ? null : $obligation->groupKey();
    }
}

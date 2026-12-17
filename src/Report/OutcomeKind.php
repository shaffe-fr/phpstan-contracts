<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

/**
 * How the proof of one group of platforms ended.
 */
enum OutcomeKind
{
    /**
     * The encoding was solved: the group has findings.
     */
    case Checked;

    /**
     * The encoding was solved and the assumptions have no solution.
     */
    case Contradictory;

    /**
     * The encoder refused the method for these platforms.
     */
    case Rejected;

    /**
     * The solver could not answer (it failed to start, or Z3 reported an error).
     */
    case SolverFailure;

    /**
     * The solver budget of the run was spent before the group was tried.
     */
    case RunBudget;
}

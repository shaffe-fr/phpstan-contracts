<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

/**
 * What the solver said about one check of a method, for one group of platforms.
 */
enum FindingVerdict
{
    /**
     * Z3 found no counterexample: the check holds.
     */
    case Proven;

    /**
     * Z3 found a counterexample.
     */
    case Refuted;

    /**
     * Z3 did not decide.
     */
    case Unknown;

    /**
     * The assumptions (parameter types and #[Requires]) have no solution, so every proof is vacuous.
     * It is the only finding of its group.
     */
    case Contradictory;
}

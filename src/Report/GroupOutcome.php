<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

use PhpstanContracts\Translate\Platform;

/**
 * What came out of the proof of one group of platforms, the platforms that share one encoding, as
 * {@see PlatformReport} takes it.
 */
final readonly class GroupOutcome
{
    /**
     * @param list<Platform> $platforms the platforms of the group
     * @param list<Finding> $findings the checks of a solved group, in the order they are reported
     */
    private function __construct(
        public OutcomeKind $kind,
        public array $platforms,
        public array $findings,
        public ?string $message,
        public string $identifier,
        public int $line,
        public bool $offersPlatformHint,
    ) {
    }

    /**
     * A solved group. A first finding that says the assumptions are contradictory makes the whole group
     * contradictory: nothing else is reported for it.
     *
     * @param list<Platform> $platforms
     * @param list<Finding> $findings
     */
    public static function checked(array $platforms, array $findings): self
    {
        foreach ($findings as $finding) {
            if ($finding->verdict === FindingVerdict::Contradictory) {
                return new self(OutcomeKind::Contradictory, $platforms, [], null, $finding->identifier, $finding->line, false);
            }
        }

        return new self(OutcomeKind::Checked, $platforms, $findings, null, '', 0, false);
    }

    /**
     * @param list<Platform> $platforms
     */
    public static function rejected(array $platforms, string $message, string $identifier, int $line, bool $offersPlatformHint = true): self
    {
        return new self(OutcomeKind::Rejected, $platforms, [], $message, $identifier, $line, $offersPlatformHint);
    }

    /**
     * @param list<Platform> $platforms
     */
    public static function solverFailure(array $platforms, string $message, int $line): self
    {
        return new self(OutcomeKind::SolverFailure, $platforms, [], $message, 'contracts.solver', $line, false);
    }

    /**
     * @param list<Platform> $platforms
     */
    public static function runBudget(array $platforms, string $message, int $line): self
    {
        return new self(OutcomeKind::RunBudget, $platforms, [], $message, 'contracts.unknown', $line, false);
    }
}

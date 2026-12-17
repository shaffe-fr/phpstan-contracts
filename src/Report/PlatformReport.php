<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformConstants;
use PhpstanContracts\Translate\Platforms;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Turns what the solver said for each group of platforms into the errors of a method.
 *
 * One group, whatever platforms it covers, gives the errors of a method that is not platform-dependent,
 * with no platform named: Z3 was asked one question, and its answer holds for each of them. Several
 * groups are merged check by check, and every message names the platforms it is about.
 *
 * Merging. A check is identified by {@see Finding::key()}. Within one group, the findings with the same
 * key are its copies of the check, numbered by position. The status of a check in a group is refuted
 * when some copy is refuted, unknown when some copy is unknown, proven when it has at least one copy and
 * every copy is proven. A platform is said to prove a check only when its group proves it, so the hint to
 * turn a platform off is given only when some platform does prove the check. Copy i of every group that
 * has one is merged into the errors of copy i.
 */
final class PlatformReport
{
    /**
     * The message of a method whose assumptions are contradictory on every platform.
     */
    private const CONTRADICTORY = 'The preconditions are contradictory: no input satisfies the parameter types and #[Requires], so every proof would be vacuous.';

    public function __construct(private readonly Platforms $platforms)
    {
    }

    /**
     * @param list<GroupOutcome> $groups one outcome for each group of platforms
     * @return list<IdentifierRuleError>
     */
    public function errors(array $groups): array
    {
        if (count($groups) <= 1) {
            return $groups === [] ? [] : $this->alone($groups[0]);
        }

        usort($groups, static fn (GroupOutcome $a, GroupOutcome $b): int => self::rank($a) <=> self::rank($b));

        $contradictory = array_values(array_filter($groups, static fn (GroupOutcome $group): bool => $group->kind === OutcomeKind::Contradictory));
        if (count($contradictory) === count($groups)) {
            return [$this->error(self::CONTRADICTORY, $contradictory[0]->identifier, $contradictory[0]->line)];
        }

        return [
            ...$this->contradictoryOn($contradictory),
            ...$this->merged($groups),
            ...$this->rejections($groups),
            ...$this->stopped($groups),
        ];
    }

    /**
     * The errors of a method with one group: today's, with no platform named.
     *
     * @return list<IdentifierRuleError>
     */
    private function alone(GroupOutcome $group): array
    {
        switch ($group->kind) {
            case OutcomeKind::Contradictory:
                return [$this->error(self::CONTRADICTORY, $group->identifier, $group->line)];
            case OutcomeKind::Checked:
                $errors = [];
                foreach ($group->findings as $finding) {
                    if ($finding->verdict === FindingVerdict::Refuted) {
                        $errors[] = $this->error(sprintf('%s Counterexample: %s.', $finding->description, $finding->counterexample), $finding->identifier, $finding->line);
                    } elseif ($finding->verdict === FindingVerdict::Unknown) {
                        $errors[] = $this->error((string) $finding->message, 'contracts.unknown', $finding->line);
                    }
                }

                return $errors;
            default:
                return [$this->error((string) $group->message, $group->identifier, $group->line)];
        }
    }

    /**
     * M6: the assumptions are contradictory on some platforms only.
     *
     * @param list<GroupOutcome> $contradictory
     * @return list<IdentifierRuleError>
     */
    private function contradictoryOn(array $contradictory): array
    {
        if ($contradictory === []) {
            return [];
        }

        $platforms = self::union(array_map(static fn (GroupOutcome $group): array => $group->platforms, $contradictory));
        $names = $this->platforms->describe($platforms);
        $values = array_map(static fn (Platform $platform): string => '"' . PlatformConstants::valueOn('PHP_OS_FAMILY', $platform) . '"', self::canonical($platforms));
        $condition = count($values) === 1
            ? 'PHP_OS_FAMILY !== ' . $values[0]
            : '!in_array(PHP_OS_FAMILY, [' . implode(', ', $values) . '], true)';

        return [$this->error(
            sprintf(
                'The preconditions are contradictory on %1$s: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on %1$s. If the method must not be called on %1$s, state it with #[Requires(\'%2$s\')]. If the code never runs on %1$s, set %3$s to false.',
                $names,
                $condition,
                $this->platforms->settings($platforms),
            ),
            $contradictory[0]->identifier,
            $contradictory[0]->line,
        )];
    }

    /**
     * The checks of the solved groups, merged.
     *
     * @param list<GroupOutcome> $groups
     * @return list<IdentifierRuleError>
     */
    private function merged(array $groups): array
    {
        /** @var array<string, array<int, list<Finding>>> $byCheck the copies of each check, by group */
        $byCheck = [];
        foreach ($groups as $index => $group) {
            if ($group->kind !== OutcomeKind::Checked) {
                continue;
            }
            foreach ($group->findings as $finding) {
                $byCheck[$finding->key()][$index][] = $finding;
            }
        }

        $errors = [];
        foreach ($byCheck as $perGroup) {
            $proven = [];
            $copies = 0;
            foreach ($perGroup as $index => $list) {
                $copies = max($copies, count($list));
                if (array_filter($list, static fn (Finding $finding): bool => $finding->verdict !== FindingVerdict::Proven) === []) {
                    $proven = self::union([$proven, $groups[$index]->platforms]);
                }
            }

            for ($copy = 0; $copy < $copies; $copy++) {
                $refuted = [];
                $unknown = [];
                foreach ($perGroup as $index => $list) {
                    $finding = $list[$copy] ?? null;
                    if ($finding?->verdict === FindingVerdict::Refuted) {
                        $refuted[] = [$finding, $groups[$index]->platforms];
                    } elseif ($finding?->verdict === FindingVerdict::Unknown) {
                        $unknown[] = [$finding, $groups[$index]->platforms];
                    }
                }

                if ($refuted !== []) {
                    $errors[] = $this->refuted($refuted, $proven);
                }
                array_push($errors, ...$this->unknown($unknown));
            }
        }

        return $errors;
    }

    /**
     * M5: a check that fails on some platforms, with the counterexample of each group that refutes it.
     *
     * @param non-empty-list<array{Finding, list<Platform>}> $refuted
     * @param list<Platform> $proven the platforms that prove every copy of the check
     */
    private function refuted(array $refuted, array $proven): IdentifierRuleError
    {
        $first = $refuted[0][0];
        $text = $first->description;
        $failing = [];
        foreach ($refuted as [$finding, $platforms]) {
            $text .= sprintf(' Counterexample on %s: %s.', $this->platforms->describe($platforms), $finding->counterexample);
            $failing = self::union([$failing, $platforms]);
        }
        if ($proven !== []) {
            $text .= sprintf(
                ' It is proven on %s. If the code never runs on %s, set %s to false.',
                $this->platforms->describe($proven),
                $this->platforms->describe($failing),
                $this->platforms->settings($failing),
            );
        }

        return $this->error($text, $first->identifier, $first->line);
    }

    /**
     * M9: a check Z3 did not decide on some platforms, one error for each distinct message.
     *
     * @param list<array{Finding, list<Platform>}> $unknown
     * @return list<IdentifierRuleError>
     */
    private function unknown(array $unknown): array
    {
        /** @var array<string, array{Finding, list<Platform>}> $byMessage */
        $byMessage = [];
        foreach ($unknown as [$finding, $platforms]) {
            $message = (string) $finding->message;
            $byMessage[$message] = [$finding, self::union([$byMessage[$message][1] ?? [], $platforms])];
        }

        $errors = [];
        foreach ($byMessage as $message => [$finding, $platforms]) {
            $errors[] = $this->error(self::onPlatforms((string) $message, $this->platforms->describe($platforms)), 'contracts.unknown', $finding->line);
        }

        return $errors;
    }

    /**
     * M8: the encoder refused the method on some platforms.
     *
     * @param list<GroupOutcome> $groups
     * @return list<IdentifierRuleError>
     */
    private function rejections(array $groups): array
    {
        $rejected = array_values(array_filter($groups, static fn (GroupOutcome $group): bool => $group->kind === OutcomeKind::Rejected));
        if ($rejected === []) {
            return [];
        }

        /** @var array<string, array{GroupOutcome, list<Platform>}> $distinct */
        $distinct = [];
        foreach ($rejected as $group) {
            $key = $group->identifier . "\0" . $group->line . "\0" . $group->message;
            $distinct[$key] = [$group, self::union([$distinct[$key][1] ?? [], $group->platforms])];
        }

        // The same refusal everywhere is today's message. Otherwise each refusal names its platforms.
        if (count($rejected) === count($groups) && count($distinct) === 1) {
            $group = $rejected[0];

            return [$this->error((string) $group->message, $group->identifier, $group->line)];
        }

        // Turning a platform off helps only when another platform is not rejected.
        $someNotRejected = count($rejected) < count($groups);
        $errors = [];
        foreach ($distinct as [$group, $platforms]) {
            $text = sprintf('Not verified on %s: %s', $this->platforms->describe($platforms), $group->message);
            if ($someNotRejected && $group->offersPlatformHint) {
                $text .= sprintf(' If the code never runs on %s, set %s to false.', $this->platforms->describe($platforms), $this->platforms->settings($platforms));
            }
            $errors[] = $this->error($text, $group->identifier, $group->line);
        }

        return $errors;
    }

    /**
     * An exhausted run budget and a failure of the solver in some groups. The other groups still report.
     *
     * @param list<GroupOutcome> $groups
     * @return list<IdentifierRuleError>
     */
    private function stopped(array $groups): array
    {
        /** @var array<string, array{GroupOutcome, list<Platform>}> $distinct */
        $distinct = [];
        foreach ($groups as $group) {
            if ($group->kind !== OutcomeKind::RunBudget && $group->kind !== OutcomeKind::SolverFailure) {
                continue;
            }
            $key = $group->identifier . "\0" . $group->line . "\0" . $group->message;
            $distinct[$key] = [$group, self::union([$distinct[$key][1] ?? [], $group->platforms])];
        }

        $errors = [];
        foreach ($distinct as [$group, $platforms]) {
            $names = $this->platforms->describe($platforms);
            // A failure of the solver concerns the machine, not the platform: the platforms are only the proofs it cut short.
            $text = $group->kind === OutcomeKind::RunBudget
                ? self::onPlatforms((string) $group->message, $names)
                : sprintf('%s (while proving for %s)', $group->message, $names);
            $errors[] = $this->error($text, $group->identifier, $group->line);
        }

        return $errors;
    }

    /**
     * `Not proven: ...` becomes `Not proven on Windows: ...`, and `Not verified: ...` likewise.
     */
    private static function onPlatforms(string $message, string $platforms): string
    {
        foreach (['Not proven:', 'Not verified:'] as $lead) {
            if (str_starts_with($message, $lead)) {
                return substr($lead, 0, -1) . ' on ' . $platforms . ':' . substr($message, strlen($lead));
            }
        }

        return sprintf('%s (on %s)', $message, $platforms);
    }

    /**
     * The groups are in the order of their first platform, in canonical order.
     */
    private static function rank(GroupOutcome $group): int
    {
        $ranks = array_map(static fn (Platform $platform): int => (int) array_search($platform, Platform::cases(), true), $group->platforms);

        return $ranks === [] ? PHP_INT_MAX : min($ranks);
    }

    /**
     * @param list<list<Platform>> $lists
     * @return list<Platform>
     */
    private static function union(array $lists): array
    {
        return self::canonical(array_merge(...$lists));
    }

    /**
     * @param list<Platform> $platforms
     * @return list<Platform>
     */
    private static function canonical(array $platforms): array
    {
        return array_values(array_filter(Platform::cases(), static fn (Platform $platform): bool => in_array($platform, $platforms, true)));
    }

    private function error(string $message, string $identifier, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier($identifier)->line($line)->build();
    }
}

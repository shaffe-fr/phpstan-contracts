<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Report;

use PhpstanContracts\Report\Finding;
use PhpstanContracts\Report\GroupOutcome;
use PhpstanContracts\Report\PlatformReport;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\Platforms;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\LineRuleError;
use PHPUnit\Framework\TestCase;

final class PlatformReportTest extends TestCase
{
    private const ENSURES = 'Postcondition #[Ensures(\'strlen($result) === strlen($line) + 1\')] can be violated.';

    private const CONTRADICTORY = 'The preconditions are contradictory: no input satisfies the parameter types and #[Requires], so every proof would be vacuous.';

    private PlatformReport $report;

    protected function setUp(): void
    {
        $this->report = new PlatformReport(new Platforms());
    }

    public function testNoGroupGivesNoError(): void
    {
        self::assertSame([], $this->report->errors([]));
    }

    public function testASingleGroupGivesTodaysErrorsWithNoPlatformNamed(): void
    {
        $errors = $this->report->errors([GroupOutcome::checked(
            [Platform::Linux, Platform::MacOs, Platform::Windows],
            [
                self::proven('contracts.overflow', 9, 'Possible integer overflow: `$a + $b` can leave the PHP int range.'),
                self::refuted(8, '$line = \'\' => $result = "\x0D\x0A"'),
                self::unknown('contracts.divisionByZero', 11, 'Possible division by zero in `$a / $b`.', 'Not proven: Z3 answered "unknown" within its limit of 10000 ms for no division by zero in `$a / $b`.'),
            ],
        )]);

        self::assertSame(
            [
                [self::ENSURES . ' Counterexample: $line = \'\' => $result = "\x0D\x0A".', 'contracts.ensuresViolated', 8],
                ['Not proven: Z3 answered "unknown" within its limit of 10000 ms for no division by zero in `$a / $b`.', 'contracts.unknown', 11],
            ],
            self::describe($errors),
        );
    }

    public function testASingleGroupThatCoversOnePlatformNamesNoPlatformEither(): void
    {
        $errors = $this->report->errors([GroupOutcome::checked([Platform::Windows], [self::refuted(8, '$line = \'\'')])]);

        self::assertSame([[self::ENSURES . ' Counterexample: $line = \'\'.', 'contracts.ensuresViolated', 8]], self::describe($errors));
    }

    public function testASingleContradictoryGroupGivesTodaysMessage(): void
    {
        $errors = $this->report->errors([GroupOutcome::checked([Platform::Linux, Platform::MacOs], [Finding::contradictory(5)])]);

        self::assertSame([[self::CONTRADICTORY, 'contracts.contradictoryRequires', 5]], self::describe($errors));
    }

    public function testASingleRejectionARunBudgetAndASolverFailureKeepTheirMessages(): void
    {
        self::assertSame(
            [['Enum App\Newline cannot be read.', 'contracts.unsupported', 7]],
            self::describe($this->report->errors([GroupOutcome::rejected([Platform::Linux, Platform::Windows], 'Enum App\Newline cannot be read.', 'contracts.unsupported', 7)])),
        );
        self::assertSame(
            [['Not verified: the solver budget of this run is exhausted.', 'contracts.unknown', 5]],
            self::describe($this->report->errors([GroupOutcome::runBudget([Platform::Linux], 'Not verified: the solver budget of this run is exhausted.', 5)])),
        );
        self::assertSame(
            [['The persistent Z3 process could not be started.', 'contracts.solver', 5]],
            self::describe($this->report->errors([GroupOutcome::solverFailure([Platform::Linux], 'The persistent Z3 process could not be started.', 5)])),
        );
    }

    public function testACheckRefutedOnOnePlatformNamesItAndSaysWhereItIsProven(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::proven('contracts.ensuresViolated', 8, self::ENSURES)]),
            GroupOutcome::checked([Platform::Windows], [self::refuted(8, '$line = \'\' => $result = "\x0D\x0A"')]),
        ]);

        self::assertSame(
            [[
                self::ENSURES . ' Counterexample on Windows: $line = \'\' => $result = "\x0D\x0A". It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false.',
                'contracts.ensuresViolated',
                8,
            ]],
            self::describe($errors),
        );
    }

    public function testTheGroupsAreReportedInCanonicalOrderWhateverOrderTheyComeIn(): void
    {
        $linux = GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::refuted(8, 'a')]);
        $windows = GroupOutcome::checked([Platform::Windows], [self::refuted(8, 'b')]);

        $expected = [[self::ENSURES . ' Counterexample on Linux and macOS: a. Counterexample on Windows: b.', 'contracts.ensuresViolated', 8]];
        self::assertSame($expected, self::describe($this->report->errors([$linux, $windows])));
        self::assertSame($expected, self::describe($this->report->errors([$windows, $linux])));
    }

    public function testACheckRefutedEverywhereNamesTheCounterexampleOfEachGroupAndGivesNoHint(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::refuted(8, 'a')]),
            GroupOutcome::checked([Platform::Windows], [self::refuted(8, 'b')]),
        ]);

        self::assertSame(
            [[self::ENSURES . ' Counterexample on Linux and macOS: a. Counterexample on Windows: b.', 'contracts.ensuresViolated', 8]],
            self::describe($errors),
        );
    }

    public function testACheckRefutedOnTwoPlatformsGivesTheHintForBoth(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux], [self::refuted(8, 'a')]),
            GroupOutcome::checked([Platform::MacOs], [self::refuted(8, 'b')]),
            GroupOutcome::checked([Platform::Windows], [self::proven('contracts.ensuresViolated', 8, self::ENSURES)]),
        ]);

        self::assertSame(
            [[
                self::ENSURES . ' Counterexample on Linux: a. Counterexample on macOS: b. It is proven on Windows. If the code never runs on Linux and macOS, set contracts.platforms.linux and contracts.platforms.macos to false.',
                'contracts.ensuresViolated',
                8,
            ]],
            self::describe($errors),
        );
    }

    public function testTheCopiesOfACheckAreMergedByPositionAndAPlatformProvesItOnlyWhenEveryCopyHolds(): void
    {
        $overflow = 'Possible integer overflow: `$a + $b` can leave the PHP int range.';
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [
                self::proven('contracts.overflow', 12, $overflow),
                Finding::refuted('contracts.overflow', 12, $overflow, 'linux'),
            ]),
            GroupOutcome::checked([Platform::Windows], [Finding::refuted('contracts.overflow', 12, $overflow, 'windows')]),
        ]);

        self::assertSame(
            [
                [$overflow . ' Counterexample on Windows: windows.', 'contracts.overflow', 12],
                [$overflow . ' Counterexample on Linux and macOS: linux.', 'contracts.overflow', 12],
            ],
            self::describe($errors),
        );
    }

    public function testACheckThatOnlyOneGroupHasIsAbsentNotProvenElsewhere(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], []),
            GroupOutcome::checked([Platform::Windows], [self::refuted(8, 'w')]),
        ]);

        self::assertSame([[self::ENSURES . ' Counterexample on Windows: w.', 'contracts.ensuresViolated', 8]], self::describe($errors));
    }

    public function testAContradictoryGroupAddsNoPlatformToWhereACheckIsProven(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux], [Finding::contradictory(5)]),
            GroupOutcome::checked([Platform::MacOs], [self::proven('contracts.ensuresViolated', 8, self::ENSURES)]),
            GroupOutcome::checked([Platform::Windows], [self::refuted(8, 'w')]),
        ]);

        self::assertSame(
            [
                [
                    'The preconditions are contradictory on Linux: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on Linux. If the method must not be called on Linux, state it with #[Requires(\'PHP_OS_FAMILY !== "Linux"\')]. If the code never runs on Linux, set contracts.platforms.linux to false.',
                    'contracts.contradictoryRequires',
                    5,
                ],
                [self::ENSURES . ' Counterexample on Windows: w. It is proven on macOS. If the code never runs on Windows, set contracts.platforms.windows to false.', 'contracts.ensuresViolated', 8],
            ],
            self::describe($errors),
        );
    }

    public function testSeveralContradictoryPlatformsAreStatedWithAnInArrayCondition(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [Finding::contradictory(5)]),
            GroupOutcome::checked([Platform::Windows], []),
        ]);

        self::assertSame(
            [[
                'The preconditions are contradictory on Linux and macOS: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on Linux and macOS. If the method must not be called on Linux and macOS, state it with #[Requires(\'!in_array(PHP_OS_FAMILY, ["Linux", "Darwin"], true)\')]. If the code never runs on Linux and macOS, set contracts.platforms.linux and contracts.platforms.macos to false.',
                'contracts.contradictoryRequires',
                5,
            ]],
            self::describe($errors),
        );
    }

    public function testContradictoryOnEveryGroupGivesTodaysMessageOnce(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [Finding::contradictory(5)]),
            GroupOutcome::checked([Platform::Windows], [Finding::contradictory(5)]),
        ]);

        self::assertSame([[self::CONTRADICTORY, 'contracts.contradictoryRequires', 5]], self::describe($errors));
    }

    public function testAnUndecidedCheckNamesThePlatformsWhereItIsUndecided(): void
    {
        $claim = 'match exhaustiveness';
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux], [self::proven('contracts.unhandledMatch', 4, 'This match expression can throw UnhandledMatchError.')]),
            GroupOutcome::checked([Platform::MacOs], [self::unknown('contracts.unhandledMatch', 4, 'This match expression can throw UnhandledMatchError.', 'Not proven: Z3 answered "unknown" within its limit of 10000 ms for ' . $claim . '.')]),
            GroupOutcome::checked([Platform::Windows], [self::unknown('contracts.unhandledMatch', 4, 'This match expression can throw UnhandledMatchError.', 'Not proven: Z3 answered "unknown" within its limit of 10000 ms for ' . $claim . '.')]),
        ]);

        self::assertSame(
            [['Not proven on macOS and Windows: Z3 answered "unknown" within its limit of 10000 ms for match exhaustiveness.', 'contracts.unknown', 4]],
            self::describe($errors),
        );
    }

    public function testDifferentUnknownMessagesAreReportedOneByOne(): void
    {
        $description = 'This match expression can throw UnhandledMatchError.';
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::unknown('contracts.unhandledMatch', 4, $description, 'Not proven: first.')]),
            GroupOutcome::checked([Platform::Windows], [self::unknown('contracts.unhandledMatch', 4, $description, 'Not proven: second.')]),
        ]);

        self::assertSame(
            [
                ['Not proven on Linux and macOS: first.', 'contracts.unknown', 4],
                ['Not proven on Windows: second.', 'contracts.unknown', 4],
            ],
            self::describe($errors),
        );
    }

    public function testAnUndecidedCheckAndARefutedOneOnTheSameCheckAreBothReported(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::unknown('contracts.ensuresViolated', 8, self::ENSURES, 'Not proven: slow.')]),
            GroupOutcome::checked([Platform::Windows], [self::refuted(8, 'w')]),
        ]);

        self::assertSame(
            [
                [self::ENSURES . ' Counterexample on Windows: w.', 'contracts.ensuresViolated', 8],
                ['Not proven on Linux and macOS: slow.', 'contracts.unknown', 8],
            ],
            self::describe($errors),
        );
    }

    public function testARejectionOnOnePlatformIsReportedWithTheHintWhenAnotherPlatformIsVerified(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::rejected([Platform::Linux, Platform::MacOs], 'Newline::from() is not supported. Give each case its own value.', 'contracts.unsupported', 3),
            GroupOutcome::checked([Platform::Windows], []),
        ]);

        self::assertSame(
            [[
                'Not verified on Linux and macOS: Newline::from() is not supported. Give each case its own value. If the code never runs on Linux and macOS, set contracts.platforms.linux and contracts.platforms.macos to false.',
                'contracts.unsupported',
                3,
            ]],
            self::describe($errors),
        );
    }

    public function testARejectionThatDoesNotOfferThePlatformHintGetsNone(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::rejected([Platform::Windows], 'The PHPDoc type does not include the value. Write it with literals.', 'contracts.unsupported', 3, false),
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], []),
        ]);

        self::assertSame(
            [['Not verified on Windows: The PHPDoc type does not include the value. Write it with literals.', 'contracts.unsupported', 3]],
            self::describe($errors),
        );
    }

    public function testEveryGroupRejectedWithDifferentMessagesGivesOneMessageForEachAndNoHint(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::rejected([Platform::Linux, Platform::MacOs], 'First reason.', 'contracts.unsupported', 3),
            GroupOutcome::rejected([Platform::Windows], 'Second reason.', 'contracts.unsupported', 3),
        ]);

        self::assertSame(
            [
                ['Not verified on Linux and macOS: First reason.', 'contracts.unsupported', 3],
                ['Not verified on Windows: Second reason.', 'contracts.unsupported', 3],
            ],
            self::describe($errors),
        );
    }

    public function testEveryGroupRejectedWithTheSameMessageGivesTodaysMessage(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::rejected([Platform::Linux, Platform::MacOs], 'Same reason.', 'contracts.unsupported', 3),
            GroupOutcome::rejected([Platform::Windows], 'Same reason.', 'contracts.unsupported', 3),
        ]);

        self::assertSame([['Same reason.', 'contracts.unsupported', 3]], self::describe($errors));
    }

    public function testARunBudgetThatRanOutInOneGroupNamesItsPlatformsAndTheOthersStillReport(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::refuted(8, 'a')]),
            GroupOutcome::runBudget([Platform::Windows], 'Not verified: the solver budget of this run is exhausted. Raise contracts.runBudgetMs.', 5),
        ]);

        self::assertSame(
            [
                [self::ENSURES . ' Counterexample on Linux and macOS: a.', 'contracts.ensuresViolated', 8],
                ['Not verified on Windows: the solver budget of this run is exhausted. Raise contracts.runBudgetMs.', 'contracts.unknown', 5],
            ],
            self::describe($errors),
        );
    }

    public function testASolverFailureInOneGroupKeepsItsTextAndNamesThePlatformsItCutShort(): void
    {
        $errors = $this->report->errors([
            GroupOutcome::checked([Platform::Linux, Platform::MacOs], [self::proven('contracts.ensuresViolated', 8, self::ENSURES)]),
            GroupOutcome::solverFailure([Platform::Windows], 'The persistent Z3 process could not be started.', 5),
        ]);

        self::assertSame(
            [['The persistent Z3 process could not be started. (while proving for Windows)', 'contracts.solver', 5]],
            self::describe($errors),
        );
    }

    /**
     * @param list<IdentifierRuleError> $errors
     * @return list<array{string, string, int}>
     */
    private static function describe(array $errors): array
    {
        return array_map(static function (IdentifierRuleError $error): array {
            self::assertInstanceOf(LineRuleError::class, $error);

            return [$error->getMessage(), (string) $error->getIdentifier(), $error->getLine()];
        }, $errors);
    }

    private static function proven(string $identifier, int $line, string $description): Finding
    {
        return Finding::proven($identifier, $line, $description);
    }

    private static function refuted(int $line, string $counterexample): Finding
    {
        return Finding::refuted('contracts.ensuresViolated', $line, self::ENSURES, $counterexample);
    }

    private static function unknown(string $identifier, int $line, string $description, string $message): Finding
    {
        return Finding::unknown($identifier, $line, $description, $message);
    }
}

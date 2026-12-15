<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Solver\AbstractZ3Runner;
use PhpstanContracts\Solver\CheckRunner;
use PhpstanContracts\Solver\Clock;
use PhpstanContracts\Solver\ProofCache;
use PhpstanContracts\Solver\RunBudget;
use PhpstanContracts\Solver\Z3Runner;
use PhpstanContracts\Tests\Fixtures\IntegerFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use ReflectionProperty;

/**
 * The same fixture and expectations as {@see IntegerRuleTest} (which uses the default persistent
 * runner), but with `contracts.persistentSolver: false`, verifying that opting out builds the
 * disposable {@see Z3Runner} with the container's shared services and reports identical diagnostics.
 */
final class DisposableSolverRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'disposable.neon';
    }

    public function testTheContainerBuildsTheDisposableRunnerWithItsSharedServices(): void
    {
        $container = self::getContainer();
        $runner = $container->getByType(CheckRunner::class);

        self::assertInstanceOf(Z3Runner::class, $runner);
        foreach ([ProofCache::class => 'cache', RunBudget::class => 'runBudget', Clock::class => 'clock'] as $service => $property) {
            self::assertSame(
                $container->getByType($service),
                (new ReflectionProperty(AbstractZ3Runner::class, $property))->getValue($runner),
                sprintf('The runner must use the container\'s %s.', $service),
            );
        }
    }

    public function testDisposableRunnerReportsTheSameDiagnostics(): void
    {
        $this->assertOutcomes([
            IntegerFixture::class => [
                // Proven.
                'sum' => [],
                'earlyReturn' => [],
                'elseIfChain' => [],
                'entryValuesSurviveReassignment' => [],
                'incrementStatements' => [],
                'decrementStatements' => [],
                'incrementWrongResult' => ['contracts.ensuresViolated'],
                'ternary' => [],
                'matchWithDefault' => [],
                'matchTrue' => [],
                'divisionAndModuloObeyTheLawsOfTruncatedDivision' => [],
                'maximumOfTwo' => [],
                'minimumOfTwo' => [],
                'absoluteValue' => [],
                'divisionGuardedByAnd' => [],
                'divisionGuardedByTernary' => [],
                'implication' => [],
                'pureOnlyIsProvenSafe' => [],
                'requiresRelatesParameters' => [],
                'returnRangeIsRespected' => [],

                // A contract that can be violated.
                'postconditionViolated' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result > 50\')] can be violated'],
                'onlyTheFailingClauseIsReported' => ['contracts.ensuresViolated: $result > 100'],
                'returnRangeIsViolated' => ['contracts.returnType: `int<0, 10>`'],

                // The automatic safety checks.
                'additionOverflows' => ['contracts.overflow: `$a + $b`'],
                'multiplicationOverflows' => ['contracts.overflow: `$a * $b`'],
                'negationOverflows' => ['contracts.overflow: `-$a`'],
                'absoluteValueOverflows' => ['contracts.overflow: `abs($a)`'],
                'divisionByZero' => ['contracts.divisionByZero: `intdiv($a, $b)`'],
                'moduloByZero' => ['contracts.divisionByZero: `$a % $b`'],
                'minimumDividedByMinusOneOverflows' => ['contracts.divisionByZero', 'contracts.overflow: `intdiv($a, $b)`'],
                'guardOfTheWrongOperand' => ['contracts.divisionByZero'],
                'matchDoesNotCoverEveryValue' => ['contracts.unhandledMatch'],
                'pathWithoutReturn' => ['contracts.missingReturn: Not every code path returns a value'],
                'contradictoryPreconditions' => ['contracts.contradictoryRequires'],
            ],
        ]);
    }
}

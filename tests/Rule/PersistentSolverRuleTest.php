<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Solver\AbstractZ3Runner;
use PhpstanContracts\Solver\CheckRunner;
use PhpstanContracts\Solver\Clock;
use PhpstanContracts\Solver\PersistentZ3Runner;
use PhpstanContracts\Solver\ProofCache;
use PhpstanContracts\Solver\RunBudget;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use ReflectionProperty;

/**
 * Verifies that explicitly setting `contracts.persistentSolver: true` builds the persistent
 * runner wired with the container's shared services. Differential equivalence with the disposable
 * runner is covered by {@see IntegerRuleTest} (default persistent) vs {@see DisposableSolverRuleTest}
 * (explicit disposable) and {@see \PhpstanContracts\Tests\Solver\PersistentVsDisposableTest}.
 */
final class PersistentSolverRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'persistent.neon';
    }

    public function testTheContainerBuildsThePersistentRunnerWithItsSharedServices(): void
    {
        $container = self::getContainer();
        $runner = $container->getByType(CheckRunner::class);

        self::assertInstanceOf(PersistentZ3Runner::class, $runner);
        // A runner built with fresh copies would silently have no proof cache directory and no run budget limit.
        foreach ([ProofCache::class => 'cache', RunBudget::class => 'runBudget', Clock::class => 'clock'] as $service => $property) {
            self::assertSame(
                $container->getByType($service),
                (new ReflectionProperty(AbstractZ3Runner::class, $property))->getValue($runner),
                sprintf('The runner must use the container\'s %s.', $service),
            );
        }
    }
}

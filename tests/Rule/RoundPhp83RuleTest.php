<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RoundPhp83;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class RoundPhp83RuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'php83.neon';
    }

    public function testRoundOfPhp83(): void
    {
        $this->assertOutcomes([
            RoundPhp83::class => [
                'removalPercent' => [],
                'nearlyAHalf' => [],
                'constantModeOnPhp83' => [],
                'enumModeOnPhp83' => ['contracts.unsupported: RoundingMode exists from PHP 8.4 on, and the code can run on PHP 8.3'],
                'nearlyAHalfBroken' => ['contracts.ensuresViolated: Counterexample: no parameters => $result = 1.0'],
            ],
        ]);
    }
}
<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\PlatformsAllOff;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class PlatformsAllOffRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'platforms-all-off.neon';
    }

    public function testEveryMethodWithAContractIsReportedWhenNoSystemIsOn(): void
    {
        $expected = ['contracts.unsupported: contracts.platforms sets linux, macos and windows to false, so there is no system to prove this method on. Set to true the systems the code runs on.'];

        $this->assertOutcomes([
            PlatformsAllOff::class => [
                'identity' => $expected,
                'positive' => $expected,
                'withoutContract' => [],
                'withoutBody' => $expected,
            ],
        ]);
    }
}

<?php
declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\MapIdentityUnknownFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class MapIdentityUnknownRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'short-timeout.neon';
    }

    public function testAnUnknownAnswerOnTwoInputMapsIsReportedAndNeverAProof(): void
    {
        $this->assertOutcomes([
            MapIdentityUnknownFixture::class => [
                'twoEqualMapsHaveTheSameCount' => ['contracts.unknown: Not proven: Z3 answered "unknown" after 2000 ms for the satisfiability of the parameter types and #[Requires], so every proof of this method may be vacuous.'],
            ],
        ]);
    }
}

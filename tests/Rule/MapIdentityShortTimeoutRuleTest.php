<?php
declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\MapIdentityShortTimeoutFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class MapIdentityShortTimeoutRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'short-timeout.neon';
    }

    public function testTwoEqualInputMapsAreDecidedWithinAShortTimeout(): void
    {
        $this->assertOutcomes([
            MapIdentityShortTimeoutFixture::class => [
                'twoEqualMapsHaveTheSameCount' => [],
            ],
        ]);
    }
}

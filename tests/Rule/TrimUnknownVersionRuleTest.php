<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\TrimUnknownVersion;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class TrimUnknownVersionRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'php83-to-86.neon';
    }

    public function testTrimNeedsKnownPhpVersions(): void
    {
        $this->assertOutcomes([
            TrimUnknownVersion::class => [
                'defaultCharacters' => ['contracts.unsupported: trim() without its second argument also strips the form feed "\\f" from PHP 8.6 on, and the code here can run on PHP 8.3.0 to 8.6.99. Write the characters, as in trim($s, " \\n\\r\\t\\v\\0"), or give the PHP versions an upper bound'],
                'writtenCharacters' => [],
            ],
        ]);
    }
}

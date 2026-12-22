<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\TrimFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class TrimRuleTest extends RuleFixtureTestCase
{
    protected static function configFile(): string
    {
        return 'php85.neon';
    }

    public function testTrim(): void
    {
        $this->assertOutcomes([
            TrimFixture::class => [
                'trimmed' => [],
                'trimsAProperty' => [],
                'hasAName' => [],
                'everyDefaultCharacter' => [],
                'theFormFeedIsKept' => [],
                'chosenCharacters' => [],
                'noCharacter' => [],
                'hasANameBroken' => ['contracts.ensuresViolated: $name = '],
                'changesNothingBroken' => ['contracts.ensuresViolated: $text = '],
                'aRange' => ['contracts.unsupported: trim() reads ".." in the characters to strip as a range, such as "a..z", which is not modelled. Write each character.'],
                'variableCharacters' => ['contracts.unsupported: The characters that trim() strips must be a string literal, not `$characters`.'],
                'anIntIsNotAString' => ['contracts.unsupported: '],
            ],
        ]);
    }
}

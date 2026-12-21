<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\StringFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class StringRuleTest extends RuleFixtureTestCase
{
    public function testStringRules(): void
    {
        $this->assertOutcomes([
            StringFixture::class => [
                'concatenation' => [],
                'aPrefixIsNotLongerThanTheText' => [],
                'everyStringContainsTheEmptyString' => [],
                'theEuroSignIsThreeBytes' => [],
                'literalsKeepQuotesBackslashesAndNulBytes' => [],
                'nonAsciiLiteralsAreTheirUtf8Bytes' => [],
                'nonEmptyStringHasPositiveLength' => [],
                'identicalStringsHaveTheSameLength' => [],
                'compoundConcatenation' => [],
                'literalsConcatenate' => [],
                'interpolationOfAString' => [],
                'concatenatingAnInteger' => [],

                'containsIsNotEndsWith' => ['contracts.ensuresViolated: Counterexample: $file = '],
                'oneCharacterIsNotOneByte' => ['contracts.ensuresViolated: $result = "\xE2\x82\xAC"'],

                'looseEqualityOfStringsIsRejected' => ['contracts.unsupported: Strings compared with =='],
                'substrIsNotSupported' => ['contracts.unsupported: Call to substr()'],
                'sortingAsAStatement' => ['contracts.unsupported: A call whose result is not used is not supported as a statement'],
                'sortingInPlace' => ['contracts.unsupported: Call to sort() is not part of the verified subset: of the array functions'],
                'orderingStringsIsRejected' => ['contracts.unsupported: Strings cannot be ordered with <: PHP compares two strings as numbers when both look like numbers, and byte by byte otherwise, which is not modelled. Compare ints instead, such as timestamps for dates or the position of a value in a list.'],
            ],
        ]);
    }
}

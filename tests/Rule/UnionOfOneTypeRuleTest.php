<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\UnionOfOneTypeFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class UnionOfOneTypeRuleTest extends RuleFixtureTestCase
{
    public function testUnionsOfOneTypeAndAccessoryStringTypes(): void
    {
        $this->assertOutcomes([
            UnionOfOneTypeFixture::class => [
                'currencyIsOneOfTheTwo' => [],
                'currencyOutsideTheTwo' => ["contracts.returnType: The returned value can violate the declared return type `'EUR'|'USD'`. Counterexample: \$euro = false => \$result = 'GBP' (return at line"],
                'aSingleStringConstant' => [],
                'aSingleStringConstantViolated' => ["contracts.returnType: `'EUR'`. Counterexample: no parameters => \$result = 'USD' (return at line"],
                'inTheFirstRange' => [],
                'fallsBetweenTheRanges' => ['contracts.returnType: `int<0, 10>|int<20, 30>`. Counterexample: $x = 11 => $result = 11 (return at line'],
                'constantInts' => [],
                'constantIntsViolated' => ['contracts.returnType: `1|2|3`. Counterexample: $first = false => $result = 4 (return at line'],
                'aParameterOfConstantStrings' => [],
                'aParameterOfConstantStringsTooWide' => ["contracts.ensuresViolated: Counterexample: \$unit = 'lbs' => \$result = 3 (return at line"],
                'aParameterOfTwoRanges' => [],
                'twoCases' => [],
                'twoCasesViolated' => ['contracts.returnType: `PhpstanContracts\\Tests\\Fixtures\\Suit::Hearts|PhpstanContracts\\Tests\\Fixtures\\Suit::Spades`. Counterexample: $red = false => $result = Suit::Clubs (return at line'],
                'oneCaseViolated' => ['contracts.returnType: `PhpstanContracts\\Tests\\Fixtures\\Suit::Hearts`. Counterexample: no parameters => $result = Suit::Clubs (return at line'],
                'aParameterOfTwoCases' => [],
                'trueConstant' => [],
                'trueConstantViolated' => ['contracts.returnType: `true`. Counterexample: $b = false => $result = false (return at line'],
                'nonFalsyProven' => [],
                'nonFalsyViolated' => ["contracts.returnType: `non-falsy-string`. Counterexample: no parameters => \$result = '0' (return at line"],
                'nonFalsyIsAssumed' => [],
                'lowercaseProven' => [],
                'lowercaseViolated' => ["contracts.returnType: `lowercase-string`. Counterexample: \$s = 'A' => \$result = 'A' (return at line"],
                'lowercaseIsAssumed' => [],
                'uppercaseProven' => [],
                'uppercaseViolated' => ["contracts.returnType: `uppercase-string`. Counterexample: no parameters => \$result = 'Abc' (return at line"],
                'numericProven' => [],
                'numericViolated' => ["contracts.returnType: `numeric-string`. Counterexample: no parameters => \$result = '1x' (return at line"],
                'numericIsAssumed' => [],
                'decimalIntProven' => [],
                'decimalIntViolated' => ["contracts.returnType: `decimal-int-string`. Counterexample: no parameters => \$result = '042' (return at line"],
                'nonDecimalIntProven' => [],
                'nonDecimalIntViolated' => ["contracts.returnType: `non-decimal-int-string`. Counterexample: no parameters => \$result = '42' (return at line"],
                'floatLiteralIsRejected' => ['contracts.unsupported: Type 1.5 is not supported in verified methods: a float literal type is not modelled'],
                'literalStringIsRejected' => ['contracts.unsupported: Type literal-string is not supported as a return type or a property'],
                'nonFalsyIsAssumedWithoutOtherFacts' => [],
                'uppercaseIsAssumed' => [],
                'numericExcludesWhatIsNotNumeric' => [],
                'decimalIntIsAssumed' => [],
                'nonDecimalIntIsAssumed' => [],
                'nonEmptyLowercaseProven' => [],
                'nonEmptyLowercaseEmpty' => ["contracts.returnType: `lowercase-string&non-empty-string`. Counterexample: no parameters => \$result = '' (return at line"],
                'nonEmptyLowercaseUpper' => ["contracts.returnType: `lowercase-string&non-empty-string`. Counterexample: no parameters => \$result = 'Abc' (return at line"],
                'holderOfAKnownCurrency' => [],
                'holderOfAnyCurrency' => ["contracts.returnType: The returned value can violate the declared return type `PhpstanContracts\\Tests\\Fixtures\\CurrencyHolder`. Counterexample: \$code = '' => \$result = CurrencyHolder(code: '') (return at line"],
                'holderOfALiteralString' => ['contracts.unsupported: Type literal-string is not supported as a return type or a property'],
                'nullableCurrencyProven' => [],
                'nullableCurrencyViolated' => ["contracts.returnType: `'EUR'|'USD'|null`. Counterexample: \$euro = true => \$result = 'GBP' (return at line"],
                'listOfLettersProven' => [],
                'listOfLettersViolated' => ["contracts.returnType: `list<'a'|'b'>`. Counterexample: no parameters => \$result = ['a', 'c'] (return at line"],
                'floatLiteralUnionIsRejected' => ['contracts.unsupported: Type 0.0|1.0 is not supported in verified methods: a float literal type is not modelled'],
                'listOfFloatLiteralsIsRejected' => ['contracts.unsupported: Type list<0.0|1.0> is not supported in verified methods: its elements have type 0.0|1.0, and a list must hold a single supported type'],
                'aClassAndAnIntIsRejected' => ['contracts.unsupported: Type int|PhpstanContracts\\Tests\\Fixtures\\Suit is not supported in verified methods (supported: int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, and nullable versions of these).'],
                'aClassStringAndAClassIsRejected' => ['contracts.unsupported: Type class-string|PhpstanContracts\\Tests\\Fixtures\\Suit is not supported in verified methods (supported: int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, and nullable versions of these).'],
            ],
        ]);
    }
}

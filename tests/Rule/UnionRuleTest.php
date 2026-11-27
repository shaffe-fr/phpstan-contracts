<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\UnionFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class UnionRuleTest extends RuleFixtureTestCase
{
    public function testUnionsOfSeveralTypesAreProvenAndRefuted(): void
    {
        $unionRefusal = 'a union is otherwise only supported as a parameter, a return value or a property, and with === and match.';

        $this->assertOutcomes([
            UnionFixture::class => [
                'identityOfIntOrFloat' => [],
                'identityOfFloatOrString' => [],
                'identityOfIntOrFalse' => [],
                'identityOfBoolOrInt' => [],
                'theMembersOrderDoesNotMatter' => [],
                'identityIsProven' => [],
                'identityIsNotAlwaysOne' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 1\')] can be violated. Counterexample: $x = '],
                'nanIsNotIdenticalToItself' => ['contracts.ensuresViolated: Counterexample: $x = NAN => $result = NAN (return at line'],
                'positiveOrFalse' => [],
                'positiveOrFalseCanBeFalse' => ['contracts.ensuresViolated: Counterexample: $x = 0 => $result = false (return at line'],
                'equalToTheLiteralFalse' => [],
                'falseIsTheLiteralMember' => [],
                'aBoolMemberIsNotTheLiteralFalse' => ['contracts.ensuresViolated: Counterexample: $x = false => $result = 0 (return at line'],
                'twoUnionsShareTheirMembers' => [],
                'aBoolMemberAgainstTheLiteralFalseOfAnotherUnion' => [],
                'anIntIsNeverAFloat' => [],
                'oneFloatIsNotOneInt' => [],
                'matchOnAUnion' => [],
                'matchOnAUnionCanTakeTheDefault' => ["contracts.ensuresViolated: Counterexample: \$x = 'a' => \$result = 'letter' (return at line"],
                // Any int but 1 or any float but 2.5 is a counterexample, and Z3 picks one.
                'matchOnAUnionNeedsADefault' => ['contracts.unhandledMatch: This match expression can throw UnhandledMatchError. Counterexample: $x = '],
                'anIntBecomesTheUnion' => [],
                'aFloatBecomesTheUnion' => [],
                'aSmallerUnionBecomesTheWiderOne' => [],
                'aSmallerUnionBecomesTheNullableOne' => [],
                'aLiteralFalseBecomesTheUnion' => [],
                'aBoolBecomesBoolOrInt' => [],
                'aVariableHoldingFalseIsTheLiteral' => [],
                'aBoolThatMayBeTrueIsNotFalse' => ['contracts.unsupported: Returns bool but the method is declared to return int|false.'],
                'anIntForAFloatOrStringReturn' => ['contracts.unsupported: Returns int but the method is declared to return float|string.'],
                'aTernaryOfAMemberAndTheUnion' => [],
                'aNullableUnion' => [],
                'aNullableUnionAfterTheNullCheck' => [],
                'aNullableUnionAgainstNull' => [],
                'aNullableUnionAgainstAMember' => [],
                'aNullableUnionAgainstAnotherType' => ['contracts.unsupported: int|float === string is always false in PHP; the operands have different types.'],
                'theRangeOfAMemberIsAssumed' => [],
                'theRangeOfAMemberIsChecked' => ['contracts.returnType: The returned value can violate the declared return type `int<0, 3>|string`. Counterexample: $x = 4 => $result = 4 (return at line'],
                'aStringFactOfAMember' => [],
                'aStringFactOfAMemberViolated' => ["contracts.returnType: `int|non-empty-string`. Counterexample: \$x = '' => \$result = '' (return at line"],
                'branchesOfAnEnumAndAnIntAreNotAUnion' => ['contracts.unsupported: Branches have different types (Suit and int).'],
                'anEnumMemberIsComparedByIdentity' => [],
                'aDataClassMember' => [],
                'aDataClassMemberIsComparedByIdentity' => ['contracts.unsupported: Objects are compared by identity with ===; compare their fields instead.'],
                'anIntAgainstADataClassUnion' => [],
                'aPhpDocFloatOrStringNeedsTheNativeType' => ['contracts.unsupported: Parameter $rate has the PHPDoc type float|string but the native type mixed, which is what PHP converts its argument to: an int argument stays an int. Declare float|string in the signature.'],
                'additionIsRejected' => ['contracts.unsupported: Expected a number (int or float) but got int|float: check its type first with is_int($x) or is_float($x); ' . $unionRefusal],
                'negationIsRejected' => ['contracts.unsupported: Expected a number but got int|float: check its type first with is_int($x) or is_float($x); ' . $unionRefusal],
                'comparisonIsRejected' => ['contracts.unsupported: Expected a number (int or float) but got int|float: check its type first with is_int($x) or is_float($x); ' . $unionRefusal],
                'looseEqualityIsRejected' => ['contracts.unsupported: A value of type int|string compared with == is compared with type juggling'],
                'concatenationIsRejected' => ['contracts.unsupported: A value of type int|string cannot be concatenated or interpolated: check its type first with is_int($x) or is_string($x); ' . $unionRefusal],
                'castToFloatIsRejected' => ['contracts.unsupported: Expected a number (int or float) but got int|string: check its type first with is_int($x); ' . $unionRefusal],
                'castToIntIsRejected' => ['contracts.unsupported: (int) of a value of type float|string is not supported: check its type first with is_float($x); ' . $unionRefusal],
                'aMemberIsNotTheUnion' => ['contracts.unsupported: Returns int|float but the method is declared to return int.'],
                'aUnionIsNotAMemberTypeOfTheOtherBranch' => ['contracts.unsupported: Branches have different types (int|float and string).'],
                'anArgumentOfAnotherTypeToAUnionParameter' => ['contracts.unsupported: Argument $x of PhpstanContracts\Tests\Fixtures\UnionFixture::takesIntOrFloat() is string, but the parameter is int|float.'],
                'anIntArgumentBecomesAFloatForAFloatOrString' => [],
                'anIntArgumentStaysAnIntForIntOrFloat' => [],
                'aStringArgumentStaysAString' => [],
                'aListOfUnionsIsRejected' => ['contracts.unsupported: Type list<float|int> is not supported in verified methods: its elements have type float|int, and a list must hold a single supported type'],
                'aListOfIntOrFloat' => ['contracts.unsupported: Type list<float|int> is not supported in verified methods: its elements have type float|int, and a list must hold a single supported type'],
                'aShapeWithAUnionField' => ['contracts.unsupported: Type float|string is not supported in verified methods: a union inside an array shape is not modelled yet. Declare the field rate with a single type.'],
                'aMixedUnionOfClassAndList' => ['contracts.unsupported: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not array.'],
                'aUnionWithAList' => ['contracts.unsupported: Type int|list<int> is not supported in verified methods: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not list<int>.'],
                'aUnionWithAnObject' => ['contracts.unsupported: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not object.'],
                'aHolderOfAUnion' => [],
                'aHolderBuiltFromAString' => [],
                'aHolderOfAPhpDocUnion' => ['contracts.unsupported: Property PhpstanContracts\Tests\Fixtures\UntypedUnionHolder::$value cannot be read in a verified method: its PHPDoc type is float|string but its native type is mixed, so an int assigned to it stays an int. Declare float|string natively'],
                'takesIntOrFloat' => [],
                'isFive' => [],
                'isFiveAsFloat' => [],
                'isAbc' => [],
                'countOfUnions' => [],
            ],
        ]);
    }
}

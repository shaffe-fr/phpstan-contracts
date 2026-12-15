<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\UnionNarrowingFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class UnionNarrowingRuleTest extends RuleFixtureTestCase
{
    public function testNarrowingATypeTestOrAComparisonWithFalse(): void
    {
        $this->assertOutcomes([
            UnionNarrowingFixture::class => [
                'normalizeRate' => [],
                'theFloatMemberHasNoOverflow' => [],
                'theIntMemberCanOverflow' => ['contracts.overflow: Possible integer overflow: `$x * 2` can leave the PHP int range. Counterexample: $x = 4611686018427387904.'],
                'earlyReturnNarrowsToTheIntMember' => [],
                'earlyReturnCanBeWrong' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result >= 0 && $result <= 100\')] can be violated. Counterexample: $x = 51 => $result = 102 (return at line'],
                'ternaryNarrows' => [],
                'conjunctionNarrowsItsRightOperand' => [],
                'disjunctionNarrowsItsRightOperand' => [],
                'threeMembers' => [],
                'elseIfChain' => [],
                'twoNarrowingsInARow' => [],
                'aSmallerUnionIsLifted' => [],
                'matchTrueOverIntOrFloatIsExhaustive' => [],
                // Any string is a counterexample, and Z3 picks one: the fragment only pins the string member.
                'matchTrueNeedsEveryMember' => ['contracts.unhandledMatch: This match expression can throw UnhandledMatchError. Counterexample: $x = \''],
                'matchTrueArmNarrows' => [],
                'falseIsExcluded' => [],
                'notIdenticalToFalse' => [],
                'falseOnTheLeft' => [],
                'theIntMemberOfAnUnrangedUnionOverflows' => ['contracts.overflow: Possible integer overflow: `$x + 1` can leave the PHP int range. Counterexample: $x = 9223372036854775807.'],
                'theLiteralFalseIsFalse' => [],
                'aContractNarrowsWithTheLiteral' => [],
                'aContractNarrowsWithTheLiteralAndFails' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'implies($result !== false, $result >= 0)\')] can be violated. Counterexample: $x = -1 => $result = -1 (return at line'],
                'aContractCanAskTheType' => [],
                'aContractCanAskTheTypeAndFails' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'is_float($result)\')] can be violated. Counterexample: $x = 0 => $result = 0 (return at line'],
                'aContractOnThreeMembers' => [],
                'requiresNarrowsTheBody' => [],
                'aNarrowedFloatMember' => [],
                'isBoolKeepsTheBoolMember' => [],
                'aBoolMemberIsNotNarrowedByFalse' => [],
                'aNullableUnion' => [],
                'theNullStaysWhenTheTypeIsExcluded' => [],
                'aNullableUnionLeftWithTwoMembers' => [],
                'aNullableIntIsNarrowedByIsInt' => [],
                'aPlainTypeAnswersAtOnce' => [],
                'aTypeThatIsNotAMemberIsNeverTrue' => [],
                'aNullableIsTheTypeOnlyWhenNotNull' => [],
                'aPropertyIsNarrowed' => [],
                'aWrongNarrowingIsAType' => ['contracts.unsupported: Returns float but the method is declared to return int.'],
                'notNarrowedAtAll' => ['contracts.unsupported: Expected a number (int or float) but got float|string: its string member would be converted to a number, which is not supported: PHP\'s conversion of numeric strings (leading and trailing whitespace, exponents, \'12abc\' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int|float parameter, such as normalizeRate(int|float $rate).'],
                'aNullableUnionIsNotNarrowedByTheNullCheck' => ['contracts.unsupported: Expected a number (int or float) but got int|string: its string member would be converted to a number, which is not supported: PHP\'s conversion of numeric strings (leading and trailing whitespace, exponents, \'12abc\' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int|float parameter, such as normalizeRate(int|float $rate).'],
                'trueIsPinned' => [],
                'trueIsPinnedAndTheContractIsWrong' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 2\')] can be violated. Counterexample: $x = true => $result = 1 (return at line'],
                'falseIsPinned' => [],
                'falseIsPinnedAndTheContractIsWrong' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 1\')] can be violated. Counterexample: $x = false => $result = 2 (return at line'],
                'notTrueKeepsTheFalseBool' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 1 || $result === 3\')] can be violated. Counterexample: $x = false => $result = 2 (return at line'],
                'notTrueKeepsTheFalseBoolAndTheContractHolds' => [],
                'aLiteralTrueMember' => [],
                'notIdenticalToTrue' => [],
                'isBoolOnALiteralFalseMember' => [],
                'notIdenticalToFalseLeavesTheNullableInt' => [],
                'isStringCanBeEmpty' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 1\')] can be violated. Counterexample: $x = \'\' => $result = 0 (return at line'],
                'isBoolCanBeFalse' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 1\')] can be violated. Counterexample: $x = false => $result = 0 (return at line'],
                'requiresIsIntAndTheContractIsWrong' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result <= 100\')] can be violated. Counterexample: $x = 100 => $result = 101 (return at line'],
                'anArmAfterAFailedArmNarrows' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result <= 100\')] can be violated. Counterexample: $x = 100 => $result = 101 (return at line'],
                'aTypeTestOfContractArithmeticIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `$result + 1` (an int that overflows becomes a float) is not modelled: apply is_int() to a variable, to $result or to a property.'],
                'aTypeTestOfAProductIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `$result * 2` (an int that overflows becomes a float) is not modelled: apply is_float() to a variable, to $result or to a property.'],
                'aTypeTestOfAbsIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `abs($result)` (an int that overflows becomes a float) is not modelled: apply is_int() to a variable, to $result or to a property.'],
                'aTypeTestOfArithmeticInAMatchArmIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `match (true) {
    default => $result + 1,
}` (an int that overflows becomes a float) is not modelled: apply is_int() to a variable, to $result or to a property.'],
                'aTypeTestOfArithmeticInAMatchConditionArmIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `match (true) {
    $x > 0 => $result * 2,
    default => 0,
}` (an int that overflows becomes a float) is not modelled: apply is_float() to a variable, to $result or to a property.'],
                'aTypeTestOfArithmeticInAnArrayItemIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `[$result + 1][0]` (an int that overflows becomes a float) is not modelled: apply is_int() to a variable, to $result or to a property.'],
                'aTypeTestOfArithmeticInAKeyedArrayItemIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `["a" => $result + 1]["a"]` (an int that overflows becomes a float) is not modelled: apply is_int() to a variable, to $result or to a property.'],
                'aTypeTestOfANegationIsRejected' => ['contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `-$x` (an int that overflows becomes a float) is not modelled: apply is_int() to a variable, to $result or to a property.'],
                'theNameOfACallOperandIsKept' => ['contracts.unsupported: Expected an int operand but got int|float: check its type first with is_int($x); a union is otherwise supported as a parameter, a return value or a property, with === and match, and in operations that every one of its members supports.'],
                'theNameOfAPropertyOperandIsKept' => ['contracts.unsupported: Expected a number (int or float) but got float|string: its string member would be converted to a number, which is not supported: PHP\'s conversion of numeric strings (leading and trailing whitespace, exponents, \'12abc\' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int|float parameter, such as normalizeRate(int|float $rate).'],
                'aTypeTestOfAVariableIsAccepted' => [],
                'aNarrowedVariableCannotBeReassigned' => ['contracts.unsupported: Variable $rate changes type from int|float to float. Assign the narrowed value to a new variable, or return early.'],
            ],
        ]);
    }
}

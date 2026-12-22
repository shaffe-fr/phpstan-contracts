<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\UnionOperationsFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class UnionOperationsRuleTest extends RuleFixtureTestCase
{
    public function testOperationsOnUnionsAreAppliedMemberByMember(): void
    {
        $stringToNumber = 'is not supported: PHP\'s conversion of numeric strings (leading and trailing whitespace, exponents, \'12abc\' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int|float parameter, such as normalizeRate(int|float $rate).';
        $stringMember = 'its string member would be converted to a number, which is not supported: PHP\'s conversion of numeric strings (leading and trailing whitespace, exponents, \'12abc\' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int|float parameter, such as normalizeRate(int|float $rate).';
        $unionRefusal = 'a union is otherwise supported as a parameter, a return value or a property, with === and match, and in operations that every one of its members supports.';
        $stable = static fn (string $operand): string => "contracts.unsupported: Integer arithmetic in a contract is mathematical, so the PHP type of `$operand` (an int that overflows becomes a float) is not modelled when it is compared with ===, !== or in_array(strict: true) against a value that may be a float: compare it with ==, or apply the comparison to a variable, to \$result or to a property.";
        $list = 'contracts.unsupported: Lists of floats cannot be compared with ===';
        $this->assertOutcomes([
            UnionOperationsFixture::class => [
                // Any int above PHP_INT_MAX / 2 or below PHP_INT_MIN / 2 is a counterexample, and Z3 picks one.
                'doublingOverflowsInTheIntMemberOnly' => ['contracts.overflow: Possible integer overflow: `$x * 2` can leave the PHP int range. Counterexample: $x = '],
                'doublingARangedIntMemberCannotOverflow' => [],
                'aFloatMemberPromotesTheResultToFloat' => [],
                'addingAFloatLiteralAlwaysGivesAFloat' => [],
                'addingAnIntKeepsTheMemberType' => [],
                'addingAnIntKeepsTheMemberTypeIsNotAlwaysInt' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'is_int($result)\')] can be violated. Counterexample: $x = '],
                'twoUnionsAreCombinedPairwise' => [],
                'aPositiveNumberIsAPositiveFloat' => [],
                'comparingTwoUnions' => [],
                'aFloatOneIsLooselyEqualToAnIntOne' => ['contracts.ensuresViolated: Counterexample: $x = 1.0 => $result = true (return at line'],
                'looseEqualityOfTheIntMember' => [],
                'aFloatDivisorIsNeverAnIntDivision' => [],
                'aFloatDivisorCanBeZero' => [
                    'contracts.divisionByZero: Possible division by zero in `$x / $d`. Counterexample: $x = ',
                    'contracts.divisionByZero: Possible division by zero in `$x / $d`. Counterexample: $x = ',
                ],
                'anIntDividedByAnIntMemberIsRejected' => ['contracts.unsupported: The "/" operator on two ints yields an int when the division is exact and a float otherwise, which is not modelled: use intdiv() for a whole quotient, cast it at once, as in (int) ceil($a / $b) or (int) floor($a / $b), to round it, or convert one operand, as in (float) $a / $b, for a ratio.'],
                'twoUnionsDividedAreRejected' => ['contracts.unsupported: The "/" operator on two ints yields an int when the division is exact and a float otherwise, which is not modelled: use intdiv() for a whole quotient, cast it at once, as in (int) ceil($a / $b) or (int) floor($a / $b), to round it, or convert one operand, as in (float) $a / $b, for a ratio.'],
                'negatingAUnion' => [],
                'negatingTheIntMemberCanOverflow' => ['contracts.overflow: Possible integer overflow: `-$x` can leave the PHP int range. Counterexample: $x = -9223372036854775808.'],
                'concatenatingAnIntOrAString' => [],
                'concatenationKeepsTheSuffix' => [],
                'castingAnIntOrAStringToString' => [],
                'concatenatingAFloatMemberIsRejected' => ['contracts.unsupported: A value of type float|string cannot be concatenated or interpolated: check its type first with is_string($x); ' . $unionRefusal],
                'castingAFloatMemberToIntCanBeInvalid' => ['contracts.invalidCast: `(int) $x` loses the value for NaN, infinities and values outside the int range'],
                'castingARangedNumberToInt' => [],
                'theSquareRootOfANumber' => [],
                'theFloorOfANumber' => [],
                'theAbsoluteValueCanOverflow' => ['contracts.overflow: Possible integer overflow: `abs($x)` can leave the PHP int range. Counterexample: $x = -9223372036854775808.'],
                'theAbsoluteValueOfARangedNumber' => [],
                'anIntIsNeverNan' => [],
                'aFloatCanBeNan' => ['contracts.ensuresViolated: Counterexample: $x = NAN => $result = true (return at line'],
                'anIntIsFinite' => [],
                'anIntIsNeverInfinite' => [],
                'aStringCastToFloatIsRejected' => ['contracts.unsupported: (float) of a string ' . $stringToNumber],
                'aStringCastToIntIsRejected' => ['contracts.unsupported: (int) of a string ' . $stringToNumber],
                'aStringInArithmeticIsRejected' => ['contracts.unsupported: A string operand of "*" ' . $stringToNumber],
                'aStringInAnOrderingIsRejected' => ['contracts.unsupported: A string operand of "<" ' . $stringToNumber],
                'aNegatedStringIsRejected' => ['contracts.unsupported: A string operand of unary "-" ' . $stringToNumber],
                'aNarrowedStringCastToFloatIsRejected' => ['contracts.unsupported: (float) of a string ' . $stringToNumber],
                'aNarrowedStringInTheSquareRootIsRejected' => ['contracts.unsupported: sqrt() of a string ' . $stringToNumber],
                'aStringMemberInArithmeticNeedsNarrowing' => ['contracts.unsupported: Expected a number (int or float) but got float|string: ' . $stringMember],
                'aStringMemberIsNotLooselyEqualToAnInt' => ['contracts.unsupported: A value of type int|string compared with == is compared with type juggling'],
                'aUnionComparedLooselyWithAStringIsRejected' => ['contracts.unsupported: A value of type int|float compared with == is compared with type juggling'],
                'isNumericIsAnExactPredicate' => [],
                'aStringCanBeNumeric' => ['contracts.ensuresViolated: Counterexample: $code = \'0\' => $result = true (return at line'],
                'anExponentIsNumeric' => [],
                'aBareExponentIsNotNumeric' => [],
                'surroundingWhitespaceIsNumeric' => [],
                'aHexadecimalStringIsNotNumeric' => [],
                'aNumberIsNumeric' => [],
                'aBoolIsNotNumeric' => [],
                'theStringMemberOfAUnionIsTested' => [],
                'aNullableStringIsTested' => [],
                'anEnumIsNotNumeric' => ['contracts.unsupported: is_numeric() is only supported on ints, floats, strings, bools and unions of them, not on a Suit.'],
                'aNarrowedNeedleOfAnotherTypeIsRejected' => ['contracts.unsupported: in_array() needs a needle of the element type of the list: got float for a list<int>.'],
                'aUnionNeedleIsOnlyFoundInANonEmptyList' => [],
                'aMatchOnALiftedProductIsRejected' => [$stable('$x * 2')],
                'aMatchOnALiftedNegationIsRejected' => [$stable('-$x')],
                'aMatchOnALiftedAbsoluteValueIsRejected' => [$stable('abs($x)')],
                'aMatchArmWithAPlainProductIsRejected' => [$stable('$n * 2')],
                'aMatchOnAPlainUnionIsAccepted' => [],
                'aUnionNeedleWithNoMatchingMemberIsRejected' => ['contracts.unsupported: in_array() with strict: true never finds a int|float in a list<string>: no member of the needle\'s type can be an element of the list. Compare with a needle of the element type instead.'],
                'aUnionNeedleCanBeFound' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === false\')] can be violated. Counterexample: $x = '],
                'aUnionNeedleWithoutStrictIsRejected' => ['contracts.unsupported: in_array() without strict: true compares with ==, which juggles a int|float; pass true as the third argument.'],
                'aUnionNeedleInALiteral' => [],
                'aLiftedProductComparedStrictlyIsRejected' => [$stable('$x * 2')],
                'aPlainIntProductComparedStrictlyWithAUnionIsRejected' => [$stable('$x * 2')],
                'aNegatedUnionComparedStrictlyIsRejected' => [$stable('-$x')],
                'aLiftedProductSearchedStrictlyInFloatsIsRejected' => [$stable('$x * 2')],
                'aLiftedProductComparedLooselyIsAccepted' => [],
                'aPlainUnionComparedStrictlyIsAccepted' => [],
                'aListLiteralOfALiftedProductIsRejected' => [$list],
                'aMatchOnAListLiteralOfALiftedProductIsRejected' => [$list],
                'aListLiteralOfALiftedNegationIsRejected' => [$list],
                'aListLiteralOfNumbersIsNotComparedStrictly' => [$list],
                'aMatchOnAListLiteralOfNumbersIsRejected' => [$list],
                'aModuloOfAStringUnionKeepsTheNarrowingHint' => ['contracts.unsupported: The "%" operator converts its operands to int; use it on ints. Here check its type first with is_int($x)'],
                'aMinimumOfAStringUnionKeepsTheNarrowingHint' => ['contracts.unsupported: min() and max() are only supported on ints'],
                'aModuloOfAUnionNeedsNarrowing' => ['contracts.unsupported: The "%" operator converts its operands to int; use it on ints. Here check its type first with is_int($x); ' . $unionRefusal],
                'aMinimumOfAUnionNeedsNarrowing' => ['contracts.unsupported: min() and max() are only supported on ints: PHP orders NaN and mixed int/float arguments in a way that is not modelled. Here check its type first with is_int($x); ' . $unionRefusal],
            ],
        ]);
    }
}

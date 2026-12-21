<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\UnionInstanceFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class UnionInstanceRuleTest extends RuleFixtureTestCase
{
    public function testInstanceofOnUnionsAndNullableDataClasses(): void
    {
        $this->assertOutcomes([
            UnionInstanceFixture::class => [
                'inKilograms' => [],
                'aPropertyOfAUnionNeedsTheClassFirst' => ['contracts.unsupported: Property access ->value is not supported on a Kg|Lb: check its class first, such as with $mass instanceof Kg.'],
                'aFalseCheckLeavesTheOtherMember' => [],
                'aTernaryNarrows' => [],
                'aConjunctionNarrowsItsRightOperand' => [],
                'aDisjunctionNarrowsItsRightOperand' => [],
                'matchOnTheClass' => [],
                'matchOnTheClassNeedsEveryMember' => ['contracts.unhandledMatch: This match expression can throw UnhandledMatchError. Counterexample: $mass = Oz(value: 0.0).'],
                'aContractAsksTheClass' => [],
                // Every float is a counterexample, and Z3 picks one: the fragment only pins that the result is a Kg.
                'aContractAsksTheClassAndFails' => ['contracts.ensuresViolated: => $result = Kg(value: '],
                'aContractNarrowsItsOwnConsequence' => [],
                'aCheckIsABool' => [],
                'anInterfaceBothMembersImplement' => [],
                'anInterfaceBothMembersImplementIsAlwaysTrue' => [],
                'anInterfaceOneMemberImplements' => [],
                'theEnumMemberOfAUnion' => [],
                'aNullableUnionIsNotNullWhenAnInstance' => [],
                'aNullableUnionOfTwoInstances' => [],
                'aNullableUnionIsNotAlwaysAnInstanceOfOneClass' => ['contracts.ensuresViolated: Counterexample: $mass = Lb(value: '],
                'aNullableUnionNarrowsWhenAnInstance' => [],
                'aNullableUnionKeepsTheNullWhenNotAnInstance' => [],
                'aNullableUnionKeepsTheNullAndCannotBeRead' => ['contracts.unsupported: $mass may be null here; check it first or use ?->.'],
                'aNullableDataClass' => [],
                'aNullableDataClassIsAnInstanceWhenNotNull' => [],
                'aNullableDataClassAgainstAnotherClass' => ['contracts.unsupported: Lb is not a member of the type ?Kg, so $mass instanceof Lb is always false; remove the check.'],
                'aNullableUnionOfOneClassAndAScalar' => [],
                'theOtherMembersStayAfterTheCheck' => [],
                'theOtherMembersCannotBeReadBeforeTheCheck' => ['contracts.unsupported: Expected a number (int or float) but got int|Kg: check its type first with is_int($x); a union is otherwise supported as a parameter, a return value or a property, with === and match, and in operations that every one of its members supports.'],
                'aMemberThatIsNotFinal' => [],
                'aMemberThatIsNotFinalCheckedWithItsOwnClass' => [],
                'aMemberThatIsNotFinalAgainstAnotherMember' => [],
                'aMemberThatIsNotFinalAgainstASubclass' => ['contracts.unsupported: $x instanceof OpenChild cannot be decided from the type Kg|Open: Open is not final, so a subclass of Open could also be an instance of OpenChild. Make Open final, or compare with a member of the union.'],
                'aMemberThatIsNotFinalAgainstAnInterfaceItDoesNotImplement' => ['contracts.unsupported: $x instanceof Heavy cannot be decided from the type Kg|Open: Open is not final, so a subclass of Open could also be an instance of Heavy. Make Open final, or compare with a member of the union.'],
                'aFinalMemberAgainstAnInterfaceItDoesNotImplement' => [],
                'aClassThatIsNotAMember' => ['contracts.unsupported: Oz is not a member of the type Kg|Lb, so $mass instanceof Oz is always false; remove the check.'],
                'aScalarUnionHasNoClass' => ['contracts.unsupported: Kg is not a member of the type int|string, so $x instanceof Kg is always false; remove the check.'],
                'aPlainDataClass' => [],
                'aPlainInt' => ['contracts.unsupported: Kg is not a member of the type int, so $x instanceof Kg is always false; remove the check.'],
                'aDynamicClass' => ['contracts.unsupported: $x instanceof with a class that is not written as a name is not supported: write the class name.'],
                'anUnknownClass' => ['contracts.unsupported: Cannot resolve class Missing; write its fully qualified name.'],
                'selfIsTheDeclaringClass' => ['contracts.unsupported: self is not a member of the type Kg|Lb, so $mass instanceof self is always false; remove the check.'],
                'aCallTakesAUnion' => [],
                'aCallReturnsAUnion' => [],
                'listsOfAUnionWithAnObjectMember' => ['contracts.unsupported: Lists of objects cannot be compared with ===: objects are compared by identity; compare the fields of the elements.'],
                'inArrayOfAUnionWithAnObjectMember' => ['contracts.unsupported: in_array() on a list of objects compares them by identity with strict: true and property by property without it, which is not modelled; compare a field instead.'],
                // Every float is a counterexample, as above.
                'aCallReturnsAUnionAndTheContractFails' => ['contracts.ensuresViolated: => $result = Kg(value: '],
                'aCallReturnsAUnionThatIsNarrowed' => [],
                'aCallArgumentOfAWiderUnion' => [],
                'aCallArgumentOfAnotherClass' => ['contracts.unsupported: Argument $mass of PhpstanContracts\\Tests\\Fixtures\\UnionInstanceFixture::toKilograms() is Oz, but the parameter is Kg|Lb.'],
                'aPropertyHoldsAUnion' => [],
                'aPropertyBuiltFromAUnion' => [],
                'aPropertyBuiltAndNarrowed' => [],
                'aPropertyThatIsNotNarrowedByAnotherPath' => ['contracts.unsupported: Property access ->value is not supported on a Kg|Lb: check its class first, such as with $other->mass instanceof Kg.'],
                'aPropertyOfANullableUnion' => [],
                'aPropertyWithAFloatOrString' => [],
                'toKilograms' => [],
                'heavy' => [],
            ],
        ]);
    }
}

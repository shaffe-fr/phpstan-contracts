<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\UnionContainerFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class UnionContainerRuleTest extends RuleFixtureTestCase
{
    public function testUnionsInsideContainersAndWidenedContainersAreProvenOrRefutedAndEverythingElseIsRejectedWithAReason(): void
    {
        $this->assertOutcomes([
            UnionContainerFixture::class => [
                'conversions' => [],
                'widensAMapOfFloats' => [],
                // Every float is a counterexample (the map always has two keys), so the solver picks the value; the key order is forced.
                'widensAMapOfFloatsClaimedToHaveThreeKeys' => ['contracts.ensuresViolated: => $result = [\'kg\' => '],
                'widensAMapOfFloatsClaimedToBeZero' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result["kg"] === 0.0\')] can be violated. Counterexample: $kilograms = '],
                'widensAMapInput' => [],
                'widensAMapInputAndKeepsItsValues' => [],
                'widensAMapInputAndClaimsAString' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'is_string($result[$key])\')] can be violated. Counterexample: $counts = ['],
                'widensAnIntKeyedMap' => [],
                'widensAMapOnlyWhereItIsBuilt' => ['contracts.unsupported: Writing to $result, an array received from outside the method, is not supported'],
                'widensAListToIntOrFloat' => [],
                'widensAListAndKeepsItsValues' => [],
                'widensAListAndClaimsAString' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'is_string($result[0])\')] can be violated. Counterexample: $numbers = ['],
                'widensAListToNullableElements' => [],
                'widensAListToNullableElementsAndClaimsNull' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result[0] === null\')] can be violated. Counterexample: $numbers = ['],
                'widensAListToANullableList' => [],
                'widensANullableList' => [],
                'widensUnionElementsToNullableUnionElements' => [],
                'widensNullableElementsToNullableUnionElements' => [],
                'widensNullableElementsAndClaimsNull' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result[0] === null\')] can be violated. Counterexample: $numbers = ['],
                'readsAnElementOfAUnionList' => [],
                'narrowsAnElementOfAUnionList' => [],
                'countsAUnionList' => [],
                'returnsAUnionListUnchanged' => [],
                'readsAUnionMapValue' => [],
                'readsAUnionMapValueWithoutAGuard' => ['contracts.undefinedKey: `$row[\'id\']` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `array_key_exists(\'id\', $row)` or `isset($row[\'id\'])`, or state the range with #[Requires]. Counterexample: $row = [].'],
                'narrowsAUnionMapValueInAContract' => [],
                'coalescesAUnionMapValue' => [],
                'returnsAUnionMapUnchanged' => [],
                'readsAUnionShapeField' => [],
                'claimsTheUnionShapeFieldIsAnInt' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'is_int($result)\')] can be violated. Counterexample: $line = [\'rate\' => 0.0, \'label\' => \'\'] => $result = 0.0'],
                'anInputShapeFieldThatTakesAnIntAsAFloat' => ['contracts.unsupported: Type array{rate: float|string, label: string} is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in an array shape, so the field rate may hold an int.'],
                'anInputMapValueThatTakesAnIntAsAFloat' => ['contracts.unsupported: Type array<string, float|string> is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in an array, so a value may hold an int.'],
                'anInputListElementThatTakesAnIntAsAFloat' => ['contracts.unsupported: Type list<float|string> is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in a list, so an element may hold an int.'],
                'aLiteralOfDifferentTypesIsStillNotAList' => ['contracts.unsupported: The elements of this list have different types (int and float); a list must hold a single type.'],
                'aListWhereAnIntKeyedArrayIsDeclared' => ['contracts.unsupported: Returns list<int> but the method is declared to return array<int, int>. A list and an array<int, V> are modelled as different types: declare list<V> (here list<int>) instead of array<int, V>.'],
                'aListParameterWhereAnIntKeyedArrayIsReturned' => ['contracts.unsupported: Returns list<int> but the method is declared to return array<int, int>. A list and an array<int, V> are modelled as different types: declare list<V> (here list<int>) instead of array<int, V>.'],
                'aMapWhereAListIsReturned' => ['contracts.unsupported: Returns array<string, int> but the method is declared to return list<int>.'],
                'aMapIsNotNarrowedByAReturn' => ['contracts.unsupported: Returns array<string, int|string> but the method is declared to return array<string, int>.'],
                'passesAMapToACallee' => [],
                'passesAListWhereAnIntKeyedArrayIsDeclared' => ['contracts.unsupported: Cannot use a list<int> where an array<int, int> is expected. A list and an array<int, V> are modelled as different types: declare list<V> (here list<int>) instead of array<int, V>.'],
                'passesAMapToAUnionCallee' => [],
                'passesAClosedShapeToACallee' => [],
                'returnsTheMapOfACallee' => [],
                'widensAMapPropertyAndComparesIt' => ['contracts.unsupported: Arrays of different types (array<string, int|string> === array<string, int>) are not compared with ===: convert them to one type, or compare count() and the values you need.'],
                'widensAMapProperty' => [],
                'sizeOf' => [],
                'sizeOfUnions' => [],
                'aRangedIntNextToAFloatInAListInput' => ['contracts.unsupported: Type float|int<0, 10> is not supported as an input: PHPStan accepts any int for its float member, so the restriction on its int member is not guaranteed. Declare int|float and state the range with #[Requires], such as #[Requires(\'!is_int($x) || ($x >= 0 && $x <= 10)\')].'],
                'aLiteralIntNextToAFloatInAListInput' => ['contracts.unsupported: Type 0|float is not supported as an input: PHPStan accepts any int for its float member, so the restriction on its int member is not guaranteed. Declare int|float and state the range with #[Requires], such as #[Requires(\'!is_int($x) || ($x >= 0 && $x <= 10)\')].'],
                'aRangedIntNextToAFloatInAShapeInput' => ['contracts.unsupported: Type float|int<0, 10> is not supported as an input: PHPStan accepts any int for its float member, so the restriction on its int member is not guaranteed. Declare int|float and state the range with #[Requires], such as #[Requires(\'!is_int($x) || ($x >= 0 && $x <= 10)\')].'],
                'aRangedIntNextToAFloatInAMapInput' => ['contracts.unsupported: Type float|int<0, 10> is not supported as an input: PHPStan accepts any int for its float member, so the restriction on its int member is not guaranteed. Declare int|float and state the range with #[Requires], such as #[Requires(\'!is_int($x) || ($x >= 0 && $x <= 10)\')].'],
                'aRangedIntNextToAFloatInAScalarInput' => ['contracts.unsupported: Type float|int<0, 10> is not supported as an input: PHPStan accepts any int for its float member, so the restriction on its int member is not guaranteed. Declare int|float and state the range with #[Requires], such as #[Requires(\'!is_int($x) || ($x >= 0 && $x <= 10)\')].'],
                'theRangeOfAnIntOrFloatStatedWithARequires' => [],
                'passesANullableListToAWiderParameter' => [],
                'countOrZero' => [],
                'singleton' => [],
            ],
        ]);
    }
}

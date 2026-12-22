<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\ArrayShapeFixture;
use PhpstanContracts\Tests\Fixtures\ListShapeFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class ArrayShapeRuleTest extends RuleFixtureTestCase
{
    public function testListShapes(): void
    {
        $this->assertOutcomes([
            ListShapeFixture::class => [
                'split' => [],
                'readingPastTheEnd' => [],
                'tooShort' => ['contracts.returnType'],
                'asAnInput' => ['contracts.unsupported: Type array{int<0, 100>, int<0, 100>} is not supported as an input: PHPStan accepts for it an array with more keys, or with its keys in another order, such as after asort(), so it is not known to be a list. Declare list<T> with #[Requires(\'count($x) === 2\')], or an array shape with string keys.'],
                'twoTypes' => ['contracts.unsupported: Type array{int, string} is not supported: the elements of a list shape must all have the same type, as in array{?string, ?string}.'],
                'optionalElement' => ['contracts.unsupported: Type array{0: int, 1?: int} is not supported: an optional element may be missing'],
            ],
        ]);
    }
    public function testShapesAreProvenOrRefutedAndEverythingElseIsRejectedWithAReason(): void
    {
        $this->assertOutcomes([
            ArrayShapeFixture::class => [
                'splitsAnAmount' => [],
                'losesACent' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result["net"] + $result["vat"] === $gross\')] can be violated. Counterexample: $gross = 0 => $result = [\'net\' => 0, \'vat\' => 1]'],
                'readsAField' => [],
                'aRequiresClauseReadsAField' => [],
                'literalInAnotherKeyOrder' => [],
                'builtFromParameters' => [],
                'nullInANullableField' => [],
                'valueInANullableField' => [],
                'coalescesAField' => [],
                'issetOnAField' => [],
                'narrowedByANullCheck' => [],
                'swapsTheFields' => [],
                'callsAMethodWithAShape' => [],
                'callsAMethodWithAnotherKeyOrder' => [],
                'netOf' => [],
                'vatOf' => [],
                'readsAShapeProperty' => [],
                'aFieldRangeIsAGoal' => ['contracts.returnType: The returned value can violate the declared return type `array{net: int<0, 50>}`'],
                'aFieldRangeIsAnAssumption' => [],
                'overflowsOnAField' => ['contracts.overflow: Possible integer overflow: `$totals[\'net\'] + $totals[\'vat\']`'],
                'readsAnUnknownKey' => ['contracts.unsupported: array{net: int, vat: int} has no key \'gross\'; its keys are \'net\' and \'vat\'.'],
                'readsWithAVariableKey' => ['contracts.unsupported: The key of an array shape must be a string literal naming one of its keys, such as $totals[\'net\'].'],
                'readsWithAnIntegerKey' => ['contracts.unsupported: The key of an array shape must be a string literal naming one of its keys'],
                'readsAsAProperty' => ['contracts.unsupported: An array shape is read with [\'net\'], not ->net.'],
                'readsAnOffsetOfAString' => ['contracts.unsupported: Reading [...] is only supported on lists and array shapes, not on a string; string offsets are not supported, use str_starts_with() or strlen().'],
                'readsAnOptionalShapeWithoutACheck' => ['contracts.unsupported: Reading [...] is only supported on lists and array shapes, not on a ?array{net: int}, which may be null here'],
                'comparesShapesStrictly' => ['contracts.unsupported: Array shapes compared with === also compare the order of their keys and any extra keys'],
                'comparesShapesLoosely' => ['contracts.unsupported: Arrays compared with == are compared loosely, with type juggling on every element'],
                'ordersShapes' => ['contracts.unsupported: Arrays cannot be ordered with <: PHP compares them by count, then key by key, which is not modelled.'],
                'matchesAShape' => ['contracts.unsupported: Array shapes compared with === also compare the order of their keys and any extra keys'],
                'countsAShape' => ['contracts.unsupported: count() of an array shape is not supported: the type array{...} does not rule out extra keys. count() is supported on lists.'],
                'searchesAShape' => ['contracts.unsupported: in_array() is only supported on a list or a list literal, not on an array shape'],
                'usesAnArrayFunction' => ['contracts.unsupported: array_sum() is only supported on a list<int>: PHP converts null, bools and numeric strings to numbers, which is not modelled. Add the elements in a foreach.'],
                'writesAKey' => ['contracts.unsupported: Writing to $totals, an array received from outside the method, is not supported: an element of it can be a PHP reference shared with the caller, and the write would change the caller\'s variable too. Build a new array in the method.'],
                'addsToAKey' => ['contracts.unsupported: Writing to $totals, an array received from outside the method, is not supported'],
                'appendsToAShape' => ['contracts.unsupported: Appending to an array shape is not supported: build a new shape literal.'],
                'writesANestedKey' => ['contracts.unsupported: Nested writes such as $a[$i][$j] = ... are not supported'],
                'destructuresAShape' => ['contracts.unsupported: Destructuring ([$a, $b] = ...) is not supported'],
                'unsetsAKey' => ['contracts.unsupported'],
                'aListLiteral' => [],
                'aLiteralMixingKeysAndNoKeys' => ['contracts.unsupported: An array literal is either a list without keys, such as [1, 2], or a shape with string keys, such as [\'net\' => 1]; mixing the two is not supported.'],
                'aLiteralWithAnIntegerKey' => [],
                'aLiteralWithAnIntegerLikeKey' => ['contracts.unsupported: The key \'1\' is converted by PHP to the int key 1: write the int 1, or a key that is not a decimal number.'],
                'aLiteralWithAVariableKey' => ['contracts.unsupported: The keys of an array literal must be string literals, such as [\'net\' => $net].'],
                'aLiteralWithADuplicateKey' => ['contracts.unsupported: Key \'net\' appears twice in this array literal; PHP keeps the last value. Write it once.'],
                'aLiteralWithASpread' => ['contracts.unsupported: Only a list<T> can be spread in a list literal, not `$other` (array{net: int}): PHP keeps the keys of other arrays'],
                'aLiteralWithAReference' => ['contracts.unsupported: References in array literals are not supported'],
                'aVariableHoldingNull' => ['contracts.unsupported: Cannot infer a type for $keyed'],
                'aVariableThatChangesItsShape' => ['contracts.unsupported: Cannot use a array{note: null} where a array{note: string} is expected.'],
                'aNullInsideChosenBranches' => ['contracts.unsupported: A array{note: null} with a null value cannot be chosen between branches'],
                'assignsANullToATypedVariable' => [],
                'anOptionalKey' => ['contracts.unsupported: Type array{net: int, vat?: int} is not supported: the optional key vat may be missing, which is not modelled.'],
                'aTuple' => ['contracts.unsupported: Type array{int, string} is not supported as an input: PHPStan accepts for it an array with more keys'],
                'anEmptyShape' => ['contracts.unsupported: Type array{} is not supported: declare list<T> for a list that may be empty.'],
                'arbitraryKeys' => ['contracts.unsupported: Type array<int|string, int> is not supported in verified methods: declare the type of the keys, array<string, V> or array<int, V>.'],
                'aUnionOfShapes' => ['contracts.unsupported: Type array{net: int}|array{vat: int} is not supported in verified methods: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not array{net: int}.'],
                'aUnionFieldType' => ['contracts.unsupported: Type array{net: float|string} is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in an array shape, so the field net may hold an int.'],
                'aFloatFieldInAnInput' => ['contracts.unsupported: Type array{rate: float} is not supported for an input: PHP does not convert the values of an array'],
                'aNullableFloatFieldInAnInput' => ['contracts.unsupported: Type array{rate: float|null} is not supported for an input'],
                'readsAFloatShapePropertyOfADataClass' => ['contracts.unsupported: Type PhpstanContracts\\Tests\\Fixtures\\FloatShapeHolder is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. None of the public readonly properties of PhpstanContracts\\Tests\\Fixtures\\FloatShapeHolder can be modelled: $rates (array{rate: float}): Type array{rate: float} is not supported for an input'],
                'aFloatFieldBuiltInTheBody' => [],
                'shapesWithDistinctNonUtf8KeysAreDistinctTypes' => ['contracts.unsupported: Branches have different types'],
            ],
        ]);
    }
}

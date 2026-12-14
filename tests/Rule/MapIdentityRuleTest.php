<?php
declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\MapIdentityFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class MapIdentityRuleTest extends RuleFixtureTestCase
{
    public function testMapsAreComparedWithIdentityInOrderAndEverythingElseIsRejectedWithAReason(): void
    {
        $floats = 'contracts.unsupported: Arrays of floats cannot be compared with ===: PHP first checks whether both are the same array in memory, so [\'k\' => NAN] === [\'k\' => NAN] is false while $a === $a is true for $a = [\'k\' => NAN]. Compare count() and the values you need, such as count($a) === count($b) && $a[\'kg\'] === $b[\'kg\'].';
        $shapes = 'contracts.unsupported: Array shapes compared with === also compare the order of their keys and any extra keys, which the type array{...} does not fix; compare the elements instead, such as $a[\'net\'] === $b[\'net\'].';
        $loose = 'contracts.unsupported: Arrays compared with == are compared loosely, with type juggling on every element ([1] == [true], [\'1e1\'] == [\'10\']); use === on lists and maps, or compare the elements.';

        $this->assertOutcomes([
            MapIdentityFixture::class => [
                'returnsTheInput' => [],
                'returnsTheInputClaimedDifferent' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result !== $rates\')] can be violated. Counterexample: $rates = [] => $result = []'],
                'theOrderOfTheKeysCounts' => [],
                'theSameWritesInTheSameOrder' => [],
                'overwritingKeepsThePosition' => [],
                'overwritingKeepsThePositionButNotTheValue' => [],
                'aMapOfTwoKeysIsNotAMapOfOne' => [],
                'aMapIsNotTheLiteralOfOneKey' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === false\')] can be violated. Counterexample: $rates = [\'kg\' => 100] => $result = true'],
                'theOrderOfTheLiteralCounts' => [],
                'aMapBuiltInTheOrderOfTheLiteral' => [],
                'comparesToTheEmptyArray' => [],
                'comparesToTheEmptyArrayWithNotIdentical' => [],
                'anIntKeyedLiteral' => [],
                'anIntKeyedLiteralInAnotherOrder' => [],
                'twoInputMapsClaimedDifferent' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === false\')] can be violated. Counterexample: $rates = [], $other = [] => $result = true'],
                'comparesTwoMapsWithNotIdentical' => [],
                'comparesMapsOfBools' => [],
                'comparesMapsWithDifferentKeys' => ['contracts.unsupported: Arrays of different types (array<string, int> === array<int, int>) are not compared with ===: convert them to one type, or compare count() and the values you need.'],
                'comparesMapsWithDifferentValueTypes' => [],
                'comparesAMapWithAList' => ['contracts.unsupported: array<string, int> === list<int> is not supported: a list and an array with keys are identical only when both are empty. Compare a list with a list, or compare count() and the values you need.'],
                'comparesAMapWithAnOpenShape' => [$shapes],
                'comparesAnIntKeyedMapWithAStringKeyedLiteral' => ['contracts.unsupported: array<int, int> === array{kg: int} is always false in PHP: the keys of one are strings and the keys of the other are ints.'],
                'comparesAMapWithALiteralOfAnotherType' => ['contracts.unsupported: Arrays of different value types (array<string, int> === array{kg: string}) are not compared with ===: convert the values first, or compare count() and the values you need.'],
                'comparesANullableMap' => ['contracts.unsupported: An array that may be null (?array<string, int> === array<string, int>) is not compared with === yet: check it with `!== null` first, then compare the arrays.'],
                'comparesMapsOfFloats' => [$floats],
                'comparesAMapOfFloatsWithALiteral' => [$floats],
                'comparesMapsOfDataClasses' => ['contracts.unsupported: Arrays of objects cannot be compared with ===: objects are compared by identity; compare the fields of the values.'],
                'comparesMapsOfShapes' => [$shapes],
                'comparesMapsLoosely' => [$loose],
                'comparesMapsWithNotEqual' => [$loose],
                'ordersMaps' => ['contracts.unsupported: Arrays cannot be ordered with <: PHP compares them by count, then key by key, which is not modelled.'],
                'ordersAMapWithALiteral' => ['contracts.unsupported: Arrays cannot be ordered with >=: PHP compares them by count, then key by key, which is not modelled.'],
            ],
        ]);
    }
}

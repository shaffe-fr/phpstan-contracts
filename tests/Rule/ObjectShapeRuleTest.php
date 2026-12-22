<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\ObjectShapeCalls;
use PhpstanContracts\Tests\Fixtures\ObjectShapeFixture;
use PhpstanContracts\Tests\Fixtures\WideRow;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class ObjectShapeRuleTest extends RuleFixtureTestCase
{
    public function testACounterexamplePrintsOnlyThePropertiesThatAreRead(): void
    {
        $this->assertOutcomes([
            WideRow::class => [
                'quotaReached' => ["contracts.ensuresViolated: Counterexample: \$code = (object) ['global_usage_limit' => 0, ...], \$used = 0 => \$result = false"],
            ],
        ]);
    }
    public function testAnObjectShapeIsPassedToACalledMethodAsTheSameRow(): void
    {
        $this->assertOutcomes([
            ObjectShapeCalls::class => [
                'sameShape' => [],
                'widerShape' => [],
                'firstFailure' => [],

                'widerShapeBroken' => ["contracts.ensuresViolated: Postcondition #[Ensures('implies(\$code->allow_custom_price === 1, \$result === null)')] can be violated. Counterexample: \$code = (object) ['allow_custom_price' => 1, 'allow_quantity_price' => 0, "],

                'missingProperty' => ['contracts.unsupported: Argument $code of PhpstanContracts\Tests\Fixtures\ObjectShapeCallee::failureOfTwoProperties() is an object shape without the property $allow_quantity_price, which the parameter declares.'],
                'otherPropertyType' => ['contracts.unsupported: Argument $code of PhpstanContracts\Tests\Fixtures\ObjectShapeCallee::failureOfTwoProperties() has the property $allow_quantity_price of type ?int, but the parameter declares it int; declare it with the same type.'],
                'returnedByTheCallee' => ['contracts.unsupported: The call to PhpstanContracts\Tests\Fixtures\ObjectShapeCallee::same() cannot be verified: Type object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} is only supported where it enters the verified method'],
                'notAnObjectShape' => ['contracts.unsupported: Argument $code of PhpstanContracts\Tests\Fixtures\ObjectShapeCallee::failureOfTwoProperties() is CartFlags, but the parameter is an object shape: pass a value of that object shape.'],
                'wideRowReturned' => ['contracts.unsupported: Type object{a: int, b: int, c: int, d: int, e: int, ...} (6 properties) is only supported where it enters the verified method'],
                'toANullableParameter' => [],
                'readByAShadowingCallee' => ['contracts.unsupported: The call to PhpstanContracts\Tests\Fixtures\ObjectShapeShadowingCallee::read() cannot be verified: $code->allow_custom_price is not supported here: PhpstanContracts\Tests\Fixtures\ObjectShapeShadowingCallee has a property $allow_custom_price that is not public'],
            ],
        ]);
    }

    public function testObjectShapesAreReadOnlyRecords(): void
    {
        $this->assertOutcomes([
            ObjectShapeFixture::class => [
                'cumulationFailure' => [],
                'usesLeft' => [],
                'totalOfTheRows' => [],

                'cumulationFailureBroken' => ["contracts.ensuresViolated: Counterexample: \$code = (object) ['allow_custom_price' => 1, 'allow_quantity_price' => 0]"],

                'returned' => ['contracts.unsupported: Type object{amount: int} is only supported where it enters the verified method: as one of its parameters or a parameter of a method it calls, an element of a list or a property of a data class it receives, as the row a query returns. Return a readonly data class or an array shape, or pass the properties the called method needs.'],
                'optionalProperty' => ['contracts.unsupported: Type object{amount: int, label?: string} is not supported: the optional property label may be missing, which is not modelled.'],
                'floatProperty' => ['contracts.unsupported: Type object{rate: float} is not supported for an input: an object shape has no native types'],
                'identity' => ['contracts.unsupported: Objects are compared by identity with ==='],
                'instanceOf' => ['contracts.unsupported: $row instanceof stdClass is not supported: an object shape can be an object of any class.'],
                'inAUnion' => ['contracts.unsupported: Type int|object{amount: int} is not supported in verified methods: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not object{amount: int}.'],
                'shadowedByAPrivateProperty' => ['contracts.unsupported: $row->hidden is not supported here: PhpstanContracts\Tests\Fixtures\ObjectShapeFixture has a property $hidden that is not public'],
                'missingProperty' => ['contracts.unsupported: The object shape of $row has no property $other'],
            ],
        ]);
    }
}
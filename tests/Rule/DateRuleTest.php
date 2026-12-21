<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\Dates\DateRules;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A date (DateTimeInterface and its subclasses) is modelled as a value of which only whether it is null is known.
 */
final class DateRuleTest extends RuleFixtureTestCase
{
    public function testOnlyWhetherADateIsNullIsRead(): void
    {
        $date = 'contracts.unsupported: DateTimeImmutable is a date, and the proof only knows whether it is null: its value, its methods and its properties are not modelled. Compare it with null, or pass what the rule needs, such as a bool or an int, instead.';
        $notHere = 'contracts.unsupported: Type DateTimeImmutable is not supported here: a date is only modelled as a parameter of the verified method or a property of a data class, of type DateTimeImmutable or ?DateTimeImmutable, and only whether it is null can be read.';

        $this->assertOutcomes([
            DateRules::class => [
                'isFirstOrder' => [],
                'allowsRepeatCode' => [],
                'parameterIsNull' => [],
                'onlyPropertyIsSet' => [],
                'subclassWithState' => [],
                'narrowedLocal' => [],
                'instanceOfTheInterface' => [],
                'coalesce' => [],
                'isMissing' => [],

                'isFirstOrderBroken' => ['contracts.ensuresViolated: Counterexample: $context = CustomerContext(firstValidatedOrderAt: a DateTimeImmutable, orderCount: '],

                'methodCall' => [$date],
                'propertyOfTheDate' => ['contracts.unsupported: PhpstanContracts\Tests\Fixtures\Dates\LaterDate is a date, and the proof only knows whether it is null'],
                'orderComparison' => ['contracts.unsupported: Expected a number (int or float) but got DateTimeImmutable: DateTimeImmutable is a date, and the proof only knows whether it is null'],
                'identity' => [$date],
                'matchOnADate' => [$date],
                'instanceOfAClassOfAnInterface' => ['contracts.unsupported: $at instanceof DateTime depends on the class of the date, which is not modelled: PhpstanContracts\Tests\Fixtures\Dates\Stamp is a date'],
                'instanceOfASubclass' => ['contracts.unsupported: $at instanceof DateTimeImmutable depends on the class of the date, which is not modelled: DateTimeInterface is a date'],
                'passedToAFunction' => ['contracts.unsupported: Call to is_object() is not part of the verified subset'],
                'returned' => [$notHere],
                'constructed' => [$notHere],
                'inAList' => [$notHere],
                'inAUnion' => ['contracts.unsupported: Type DateTimeImmutable|int is not supported in verified methods: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not DateTimeImmutable.'],
                'contextInAList' => ['contracts.unsupported: in_array() on a list of objects compares them by identity'],
                'passedToAHelper' => [$notHere],
            ],
        ]);
    }
}

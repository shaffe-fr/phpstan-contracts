<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\Dates\DateRules;
use PhpstanContracts\Tests\Fixtures\Dates\LaterDate;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A date (DateTimeInterface and its subclasses) is modelled as a value of which only its order among the dates, and whether it is null, are known.
 */
final class DateRuleTest extends RuleFixtureTestCase
{
    public function testOnlyTheOrderOfADateAndWhetherItIsNullAreRead(): void
    {
        $date = 'contracts.unsupported: DateTimeImmutable is a date, and the proof only knows whether it is null and whether it is before or after another date: its value, its methods and its properties are not modelled. Compare it with null, or with another date using <, <=, >, >=, == or !=, or pass what the rule needs, such as a bool or an int, instead.';
        $notHere = 'contracts.unsupported: Type DateTimeImmutable is not supported here: a date is only modelled as a parameter of the verified method or a property of a data class, of type DateTimeImmutable or ?DateTimeImmutable, and only whether it is null and how it compares with another date can be read.';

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
                'comparedWithANullable' => ['contracts.unsupported: A date that may be null cannot be compared with another one: PHP converts null and the date to bools. Check it first with `!== null`.'],
                'looselyComparedWithANullable' => ['contracts.unsupported: A date that may be null cannot be compared with another one'],
                'comparedWithAnInt' => ['contracts.unsupported: A date is only compared with another date, not DateTimeImmutable with int: DateTimeImmutable is a date'],
                'comparedWithAnotherObject' => ['contracts.unsupported: A date is only compared with another date, not DateTimeImmutable with CustomerContext'],

                'isStillValid' => [],
                'isWithin' => [],
                'isTransitive' => [],
                'earliest' => [],
                'orderComparison' => ['contracts.ensuresViolated: Counterexample: $a = DateTimeImmutable('],
                'isStillValidBroken' => ['contracts.ensuresViolated: Counterexample: $until = DateTimeImmutable('],
                'propertyBroken' => ['contracts.ensuresViolated: Counterexample: $context = CustomerContext(firstValidatedOrderAt: DateTimeImmutable('],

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

    /**
     * What the model says of PHP: dates of any class and time zone are ordered by timestamp, then by microseconds.
     */
    public function testPhpOrdersDatesByTheirInstant(): void
    {
        $dates = [
            new \DateTimeImmutable('2024-01-01 00:00:00.5 UTC'),
            new \DateTime('2024-01-01 01:00:00.5 Europe/Paris'),
            new LaterDate('2024-01-01 00:00:00.500001 UTC'),
            new LaterDate('2023-12-31 19:00:00.4 America/New_York'),
            new \DateTimeImmutable('1066-10-14'),
            new \DateTime('@' . PHP_INT_MIN),
            new \DateTimeImmutable('@' . PHP_INT_MAX),
        ];
        foreach ($dates as $a) {
            foreach ($dates as $b) {
                $order = [$a->getTimestamp(), (int) $a->format('u')] <=> [$b->getTimestamp(), (int) $b->format('u')];
                self::assertSame([$order < 0, $order <= 0, $order > 0, $order >= 0, $order === 0, $order !== 0], [$a < $b, $a <= $b, $a > $b, $a >= $b, $a == $b, $a != $b]);
                self::assertSame($order >= 0, $a instanceof \DateTimeImmutable ? DateRules::isStillValid($a, $b) : $a >= $b);
            }
        }
    }
}

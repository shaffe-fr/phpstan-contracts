<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\EnumFixture;
use PhpstanContracts\Tests\Fixtures\EnumInterfaces\EnumInterfaceProbe;
use PhpstanContracts\Tests\Fixtures\EnumFromFixture;
use PhpstanContracts\Tests\Fixtures\Stock;
use PhpstanContracts\Tests\Fixtures\SymbolNames;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class EnumRuleTest extends RuleFixtureTestCase
{
    public function testEnumRules(): void
    {
        $this->assertOutcomes([
            EnumFixture::class => [
                'exhaustiveMatchOnAPureEnum' => [],
                'enumIdentity' => [],
                'matchAgreesWithTheIntBackingValue' => [],
                'stringBackingValue' => [],
                'caseName' => [],
                'fromTheValueOfACaseGivesTheCase' => [],
                'fromAnIntegerLiteral' => [],
                'tryFromAnUnknownValueIsNull' => [],
                'tryFromWithADefault' => [],
                'fullyQualifiedNamesAreResolvedInContracts' => [],

                'matchWithAMissingCase' => ['contracts.unhandledMatch: Counterexample: $suit = Suit::Clubs'],
                'fromAnUntrustedString' => ['contracts.invalidEnumValue: `\PhpstanContracts\Tests\Fixtures\Code::from($raw)` can throw ValueError'],
                'fromAnUnboundedInteger' => ['contracts.invalidEnumValue: `\PhpstanContracts\Tests\Fixtures\Level::from($n)`'],

                'valueOfAPureEnumDoesNotExist' => ['contracts.unsupported: not a backed enum'],
                'casesIsNotSupported' => ['contracts.unsupported: PhpstanContracts\Tests\Fixtures\Suit::cases() is built into PHP, so there is no body to translate; write the cases you need as a list, such as [Suit::Hearts, Suit::Spades, ...].'],
                'tryFromNeedsTheBackingType' => ['contracts.unsupported: Code::tryFrom() expects a string'],
            ],
        ]);
    }

    public function testSelfAndThisInsideAnEnum(): void
    {
        $this->assertOutcomes([
            Stock::class => [
                'fromQuantity' => [],
                'staticIsTheEnumItself' => [],
                'tryFromThroughSelf' => [],
                'constantHoldingACase' => [],
                'isPurchasable' => [],
                'identityOfThis' => [],
                'valueOfThis' => [],
                'nameOfThis' => [],
                'thisInAPreconditionOnly' => [],

                'isPurchasableBroken' => ['contracts.ensuresViolated: Counterexample: $this = Stock::TemporarilyUnavailable => $result = true'],
                'partialMatchOnThis' => ['contracts.unhandledMatch: Counterexample: $this = Stock::TemporarilyUnavailable.'],

                'methodCallOnThis' => [],
                'noThisInAStaticMethod' => ['contracts.unsupported: There is no $this in a static method.'],
            ],
        ]);
    }

    /**
     * `Order\Status` and `Order_Status`, or `A::B_C` and `A_B::C`, are different names and must stay apart in the solver.
     */
    public function testDifferentNamesGiveDifferentSymbols(): void
    {
        $this->assertOutcomes([
            SymbolNames::class => [
                'sumOfTwoEnumsWithCloseNames' => ['contracts.ensuresViolated: Counterexample: $modern = Status::'],
                'casesWhoseNamesJoinTheSameWay' => ['contracts.ensuresViolated: Counterexample: $a = A::'],
            ],
        ]);
    }

    public function testFromIsBuiltInOnlyForBackedEnums(): void
    {
        $this->assertOutcomes([
            EnumFromFixture::class => [
                'callsTheFromOfAPureEnum' => [],
                'fromOfAPureEnumWithoutOne' => ['contracts.unsupported: Flag is not a backed enum, so it has no from().'],
                'tryFromOfAnEnumWithAnUnfoldedValue' => [],
                'valueOfAnEnumWithAnUnfoldedValue' => [],
                'tryFromOfAnEnumWithAnUnevaluatedValue' => ['contracts.unsupported: SystemName::tryFrom() is not supported: Enum PhpstanContracts\Tests\Fixtures\SystemName evaluates all its cases and constants when one is read, and its case Os is refused: The value of case PhpstanContracts\Tests\Fixtures\SystemName::Os reads PHP_OS, the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is \'Linux\', \'Darwin\' or \'Windows\' on the systems the proofs cover.'],
                'valueOfAnEnumWithAnUnevaluatedValue' => ['contracts.unsupported: ->value of SystemName is not supported: Enum PhpstanContracts\Tests\Fixtures\SystemName evaluates all its cases and constants when one is read, and its case Os is refused'],
                'nameOfAnEnumWithAnUnevaluatedValue' => [],
                'caseOfAnEnumWithAnUnfoldedValue' => [],
            ],
        ]);
    }

    /**
     * cases(), from() and tryFrom() that an interface gets from UnitEnum or BackedEnum are the built-in methods
     * themselves; an interface that declares one of them makes PHP check its signature, which is not modelled.
     */
    public function testInterfacesThatExtendTheEnumInterfaces(): void
    {
        $refused = 'contracts.unsupported: The enum PhpstanContracts\Tests\Fixtures\EnumInterfaces\%s implements an interface that declares the method %s() that every backed enum has, which PHP checks when it declares PhpstanContracts\Tests\Fixtures\EnumInterfaces\%1$s, and can reject with a fatal error, in a way the extension does not model. Rename %2$s() in the interface, or do not implement it in the enum.';

        $this->assertOutcomes([
            EnumInterfaceProbe::class => [
                'isPaid' => [],
                'isHigh' => [],
                'isRound' => [],
                'isSmall' => [],
                'isPaidBroken' => ['contracts.ensuresViolated: Counterexample: $status = Status::'],
                'passes' => [sprintf($refused, 'Grade', 'cases')],
                'isGood' => [sprintf($refused, 'Mark', 'from')],
                'titledByTrait' => [],
                'ownCases' => ['contracts.unsupported: The enum PhpstanContracts\Tests\Fixtures\EnumInterfaces\OwnCases declares the method cases() that PHP provides to every enum, which PHP rejects with a fatal error when it declares PhpstanContracts\Tests\Fixtures\EnumInterfaces\OwnCases. Rename the method, or remove it from PhpstanContracts\Tests\Fixtures\EnumInterfaces\OwnCases.'],
                'ownFrom' => ['contracts.unsupported: The enum PhpstanContracts\Tests\Fixtures\EnumInterfaces\OwnFrom declares the method from() that PHP provides to every backed enum, which PHP rejects with a fatal error'],
                'ownCasesThroughInterface' => ['contracts.unsupported: The enum PhpstanContracts\Tests\Fixtures\EnumInterfaces\OwnCasesThroughInterface declares the method cases() that PHP provides to every enum'],
                'missingFrom' => ['contracts.unsupported: The enum PhpstanContracts\Tests\Fixtures\EnumInterfaces\MissingFrom does not declare the method from() of PhpstanContracts\Tests\Fixtures\EnumInterfaces\PureFrom, which PHP rejects with a fatal error when it declares PhpstanContracts\Tests\Fixtures\EnumInterfaces\MissingFrom. Declare from() in PhpstanContracts\Tests\Fixtures\EnumInterfaces\MissingFrom.'],
                'missingTitle' => ['contracts.unsupported: The enum PhpstanContracts\Tests\Fixtures\EnumInterfaces\MissingTitle does not declare the method title() of PhpstanContracts\Tests\Fixtures\EnumInterfaces\Titled, which PHP rejects with a fatal error'],
            ],
        ]);
    }
}

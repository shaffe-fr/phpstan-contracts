<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\ContractCallFixture;
use PhpstanContracts\Tests\Fixtures\ContractCallStage;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class ContractCallRuleTest extends RuleFixtureTestCase
{
    public function testAContractCallsTheMethodsOfAnEnum(): void
    {
        $this->assertOutcomes([
            ContractCallStage::class => [
                'rank' => [],
                'isFinal' => [],
                'initial' => [],
                'canBecome' => [],
                'canBecomeBroken' => ['contracts.ensuresViolated: Counterexample: $this = '],
                'next' => [],
                'callsNextTwice' => [],
                'violatesThePreconditionOfNext' => ['contracts.requiresViolated: ' . ContractCallStage::class . '::next() can violate its precondition #[Requires(\'!$this->isFinal()\')]. Counterexample: $this = '],
                'rankOfAnOpenOne' => [],
                'throwsTooRarely' => ['contracts.throwsViolated: Counterexample: $this = ContractCallStage::Cancelled'],
                'contradictsItself' => ['contracts.contradictoryRequires'],
            ],
        ]);
    }

    public function testACallInAContractIsTranslatedLikeOneInABody(): void
    {
        $this->assertOutcomes([
            ContractCallFixture::class => [
                'double' => [],
                'half' => [],
                'strictlyPositive' => [],
                'holdsANegative' => [],
                'rate' => [],
                'limit' => [],
                'onlyTwo' => [],

                'doubles' => [],
                'doublesBroken' => ['contracts.ensuresViolated: #[Ensures(\'$result === self::double($x)\')] can be violated. Counterexample: $x = '],
                'capped' => [],
                'cappedBroken' => ['contracts.ensuresViolated: Counterexample: $x = '],
                'guardsThePrecondition' => [],
                'boundedLoop' => [],
                'overKeys' => [],
                'dataObjects' => [],
                'typeOfACallResult' => [],
                'meetsAPreconditionThatCalls' => [],
                'codes' => [],
                'aCallThatPhpNeverMakes' => [],
                'aCallMadeOnlyWhenNeeded' => [],
                'breaksAPreconditionThatCalls' => ['contracts.requiresViolated: ::onlyTwo() can violate its precondition #[Requires(\'self::double($x) === 4\')]'],

                'overflowsInTheCalledMethod' => ['contracts.overflow: `$x * 2` can leave the PHP int range, in the call to ' . ContractCallFixture::class . '::double().'],
                'overflowsInAnArgument' => ['contracts.overflow: `$x + 1` can leave the PHP int range. Counterexample: $x = 9223372036854775807'],
                'overflowsInTheSumOfAnArgument' => ['contracts.overflow: `array_sum($amounts)` can leave the PHP int range.'],
                'violatesAPrecondition' => ['contracts.requiresViolated: ::half() can violate its precondition #[Requires(\'$x >= 0\')]. Counterexample: $x = -'],

                'callsAMethodThatThrows' => ['contracts.unsupported: The call to ' . ContractCallFixture::class . '::strictlyPositive() cannot be verified: throw is not supported in a method that a contract calls: the contract would have no value on that path.'],
                'recursion' => ['contracts.unsupported: Recursive calls are not supported: ' . ContractCallFixture::class . '::recursion() is already being translated.'],
                'onANullable' => ['contracts.unsupported: $stage may be null here; check it first.'],
                'unboundedLoopInARequires' => ['contracts.loopBound: otherwise raise contracts.loopUnroll, in the call to ' . ContractCallFixture::class . '::holdsANegative(). Counterexample: '],
                'unboundedLoopInAnEnsuresBroken' => [
                    'contracts.loopBound: otherwise raise contracts.loopUnroll. Counterexample: ',
                    'contracts.loopBound: in the call to ' . ContractCallFixture::class . '::holdsANegative()',
                    'contracts.ensuresViolated: Counterexample: $amounts = ',
                ],
            ],
        ]);
    }

    /**
     * What the contracts say, evaluated by PHP for every case and every int of the declared range.
     */
    public function testWhatIsProvenHoldsInPhp(): void
    {
        foreach (ContractCallStage::cases() as $from) {
            foreach (ContractCallStage::cases() as $to) {
                $allowed = $from->canBecome($to);
                self::assertTrue(!$from->isFinal() || !$allowed);
                self::assertTrue(!$allowed || $to->rank() > $from->rank());
            }
            if (!$from->isFinal()) {
                self::assertSame($from->rank() + 1, $from->next()->rank());
                self::assertSame($from->rank(), $from->rankOfAnOpenOne());
            }
        }
        self::assertTrue(ContractCallStage::initial()->callsNextTwice()->isFinal());

        $double = new \ReflectionMethod(ContractCallFixture::class, 'double');
        $half = new \ReflectionMethod(ContractCallFixture::class, 'half');
        for ($x = 0; $x <= 1000; ++$x) {
            self::assertSame($double->invoke(null, $x), ContractCallFixture::doubles($x));
            self::assertSame($x, $half->invoke(null, ContractCallFixture::doubles($x)));
        }
        foreach ([[], [1, -2], [0, 3], [-1, -1, -1]] as $amounts) {
            $negative = new \ReflectionMethod(ContractCallFixture::class, 'holdsANegative');
            self::assertSame($negative->invoke(null, $amounts), ContractCallFixture::boundedLoop($amounts));
        }
    }
}

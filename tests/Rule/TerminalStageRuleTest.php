<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Tests\Fixtures\TerminalStage;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use PhpstanContracts\Translate\Encoding;

final class TerminalStageRuleTest extends RuleFixtureTestCase
{
    public function testAFalsePropertyOverPairsOfCasesHasACounterexample(): void
    {
        $this->assertOutcomes([
            TerminalStage::class => [
                'terminalStates' => [],
                'isTerminal' => [],
                'progressRank' => [],
                'terminalOutranksBroken' => ['contracts.ensuresViolated: $a = TerminalStage::Returned, $b = TerminalStage::PartiallyDelivered => $result = false'],
                'terminalOutranksExceptReturned' => [],
            ],
        ]);

        foreach (TerminalStage::cases() as $a) {
            foreach (TerminalStage::cases() as $b) {
                self::assertTrue(TerminalStage::terminalOutranksExceptReturned($a, $b));
                self::assertSame($a !== TerminalStage::Returned || $b !== TerminalStage::PartiallyDelivered, TerminalStage::terminalOutranksBroken($a, $b));
            }
        }
    }

    /** `in_array()` over such a list needs no quantifier, on which Z3 may answer `unknown` instead of a counterexample. */
    public function testOnlyTheListThatIsALiteralHasKnownElements(): void
    {
        $encoding = new Encoding();
        $list = Sort::list(Sort::int());
        $elements = [Smt::int(3), Smt::int(4)];
        $literal = $encoding->define('list', Smt::listLiteral($list, $elements, $encoding->fresh('base', $list)));
        $encoding->markLiteralList($literal, $elements);

        self::assertSame($elements, $encoding->literalElements($encoding->define('copy', $literal)));
        self::assertNull($encoding->literalElements($encoding->fresh('other', $list)));
        self::assertNull($encoding->literalElements($encoding->define('longer', Smt::listAppend($literal, Smt::int(5)))));
    }
}

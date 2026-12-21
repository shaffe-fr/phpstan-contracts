<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\OverKeysFixture;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class OverKeysRuleTest extends RuleFixtureTestCase
{
    public function testAllAndCountIfOverTheKeysOfAList(): void
    {
        $this->assertOutcomes([
            OverKeysFixture::class => [
                'discountEachLine' => [],
                'negatives' => [],
                'sumOfPositives' => [],
                'nested' => [],
                'onTheEmptyList' => [],

                'discountEachLineBroken' => ['contracts.ensuresViolated: Counterexample: $lineTotals = ['],
                'negativesBroken' => ['contracts.ensuresViolated: Counterexample: $amounts = ['],

                'someAmountIsNotPositive' => ['contracts.loopBound: The proof expands all() over the first 10 keys of the list, and $amounts can have more. This is a limit of the proof, not a bug in the code. If the real maximum is known, add #[Requires(\'count($amounts) <= 50\')]; otherwise raise contracts.loopUnroll.'],
                'fewNegatives' => ['contracts.loopBound: The proof expands count_if() over the first 10 keys of the list, and $amounts can have more.'],
                'readsPastTheEnd' => ['contracts.undefinedKey: `$amounts[$i + 1]` can read a key that does not exist'],

                'notAnArrowFunction' => ['contracts.unsupported: all() takes a list and an arrow function of one key, such as all($result, fn (int $i): bool => $result[$i] >= 0).'],
                'onAMap' => ['contracts.unsupported: all() is only supported on a list, and its first argument has the type array<string, int>.'],
                'inTheBody' => ['contracts.unsupported: all() exists only in contracts'],
            ],
        ]);
    }
}
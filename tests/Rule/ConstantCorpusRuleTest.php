<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Tests\Fixtures\ConstantCorpusEndToEnd;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use ReflectionClass;

/**
 * The path from a value of the constant evaluator to the SMT literal, end to end: each constant of
 * {@see \PhpstanContracts\Tests\Fixtures\CorpusValues} (one per production family of the differential
 * corpus) is returned under a postcondition that PHP holds and one that PHP refutes. The extension must
 * prove the first and refute the second, and PHP itself decides which is which.
 */
final class ConstantCorpusRuleTest extends RuleFixtureTestCase
{
    public function testEveryValueReachesTheSolverAsPhpComputesIt(): void
    {
        $expectations = [];
        foreach ($this->contracts() as $method => [$contract, $holds]) {
            self::assertSame(!str_ends_with($method, 'Refuted'), $holds, sprintf('PHP %s #[Ensures(\'%s\')] of %s().', $holds ? 'holds' : 'refutes', $contract, $method));
            $expectations[$method] = $holds ? [] : ['contracts.ensuresViolated: Postcondition #[Ensures(\'' . $contract . '\')] can be violated.'];
        }

        $this->assertOutcomes([ConstantCorpusEndToEnd::class => $expectations]);
    }

    /**
     * Each method's postcondition, and whether PHP holds it for what the method returns.
     *
     * @return array<string, array{string, bool}>
     */
    private function contracts(): array
    {
        $contracts = [];
        foreach ((new ReflectionClass(ConstantCorpusEndToEnd::class))->getMethods() as $method) {
            $attribute = $method->getAttributes(Ensures::class)[0] ?? null;
            $contract = $attribute?->getArguments()[0] ?? null;
            self::assertIsString($contract, $method->getName() . '() has a postcondition.');
            $result = $method->invoke(null);
            $contracts[$method->getName()] = [$contract, (static fn (mixed $result): mixed => eval('return ' . $contract . ';'))($result) === true];
        }

        return $contracts;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\Generators;
use PhpstanContracts\Tests\Fixtures\StatementFixture;
use PhpstanContracts\Tests\Fixtures\TypeFixture;
use PhpstanContracts\Tests\Fixtures\IntTruthiness;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class StatementRuleTest extends RuleFixtureTestCase
{
    public function testAnIntIsTrueWhenItIsNotZero(): void
    {
        $this->assertOutcomes([
            IntTruthiness::class => [
                'refusesCustomPrice' => [],
                'asACondition' => [],
                'negativeIsTrueToo' => ['contracts.ensuresViolated: Counterexample: $flag = -'],
                'aFloatStaysRefused' => ['contracts.unsupported: Expected a bool expression but got float (implicit truthiness is not supported).'],
                'aStringStaysRefused' => ['contracts.unsupported: Expected a bool expression but got string (implicit truthiness is not supported).'],
                'aUnionStaysRefused' => ['contracts.unsupported: Expected a bool expression but got int|false'],
            ],
        ]);
    }
    public function testUnsupportedStatementsAndExpressionsAreRejectedWithAReason(): void
    {
        $this->assertOutcomes([
            StatementFixture::class => [
                'matchWithOnlyADefault' => [],
                'helper' => [],
                'callsAnotherMethod' => [],
                'castToString' => [],

                'whileLoop' => ['contracts.unsupported: Only foreach over a list is supported: a while, do or for loop needs a termination argument'],
                'forLoop' => ['contracts.unsupported: Only foreach over a list is supported: a while, do or for loop needs a termination argument'],
                'doWhileLoop' => ['contracts.unsupported: Only foreach over a list is supported: a while, do or for loop needs a termination argument'],
                'switchStatement' => ['contracts.unsupported: switch is not supported; use match'],
                'tryCatch' => ['contracts.unsupported: try/catch is not supported'],
                'throwStatement' => ['contracts.unexpectedThrow: `throw new \\InvalidArgumentException(\'negative\')` can be reached where no #[Throws] allows it. Counterexample: $n = -'],
                'increment' => ['contracts.overflow: Possible integer overflow: `$n + 1`'],
                'incrementOnAString' => ['contracts.unsupported: Increment and decrement are only supported on an int or a float variable, not on a string'],
                'echoStatement' => ['contracts.unsupported: Side effects and global or static state are forbidden'],
                'bareReturn' => ['contracts.unsupported: A bare return is not supported'],
                'variableChangesType' => ['contracts.unsupported: Variable $x changes type from int to bool'],
                'variableDefinedInOneBranchOnly' => ['contracts.unsupported: Variable $x is not defined at this point'],
                'writesAProperty' => ['contracts.unsupported: Only assignments to local variables are allowed'],
                'callsAnUnknownFunction' => ['contracts.unsupported: Call to strtoupper() is not part of the verified subset'],
                'closure' => ['contracts.unsupported: Closures are not supported'],
                'arrayLiteral' => [],
                'shortTernary' => ['contracts.unsupported: The short ternary'],
                'power' => ['contracts.unsupported: Operator "**" is not part of the verified subset'],
                'spaceship' => ['contracts.unsupported: Operator "<=>" is not part of the verified subset'],
                'truthiness' => ['contracts.unsupported: Expected a bool expression but got ?int (implicit truthiness is not supported).'],
                'variableVariable' => ['contracts.unsupported: Variable variables ($$name) are forbidden'],
                'instanceOfCheck' => ['contracts.unsupported: Segment is not a member of the type Point, so $point instanceof Segment is always false; remove the check.'],
                'unknownConstant' => ['contracts.unsupported: Constant PHP_OS is not part of the verified subset'],
            ],
        ]);
    }

    public function testUnsupportedTypesAreRejectedOnTheParameterOrTheReturnType(): void
    {
        $this->assertOutcomes([
            TypeFixture::class => [
                'everySupportedTypeIsAccepted' => [],

                'arrayParameter' => [],
                'mixedParameter' => ['contracts.unsupported: Type mixed is not supported'],
                'unionOfDifferentTypes' => [],
                'intOrFloat' => [],
                'objectParameter' => ['contracts.unsupported: Type object is not supported'],
                'callableParameter' => ['contracts.unsupported: Type callable'],
                'closureParameter' => ['contracts.unsupported'],
                'interfaceParameter' => ['contracts.unsupported: only concrete readonly data classes are'],
                'voidReturn' => ['contracts.unsupported: Type void is not supported'],
                'arrayReturn' => ['contracts.unsupported: Type array is not supported'],
                'variadicParameter' => ['contracts.unsupported: Variadic and by-reference parameters are not supported'],
                'byReferenceParameter' => ['contracts.unsupported: Variadic and by-reference parameters are not supported'],
                'parameterNamedResult' => ['contracts.invalidContract: reserved for #[Ensures]'],
            ],
        ]);
    }

    public function testAYieldAnywhereMakesAGenerator(): void
    {
        $this->assertOutcomes([
            Generators::class => [
                'yieldAfterTheReturn' => ['contracts.unsupported: Generators are not supported: a yield anywhere in the body, even in unreachable code, makes the method return a Generator.'],
                'yieldInADeadBranch' => ['contracts.unsupported: Generators are not supported'],
                'callsAGenerator' => ['contracts.unsupported: PhpstanContracts\Tests\Fixtures\Generators::five() contains a yield, so calling it returns a Generator.'],
                'yieldInAClosureBelongsToTheClosure' => [],
                'five' => [],
            ],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\PdcAliased;
use PhpstanContracts\Tests\Fixtures\PdcInherits;
use PhpstanContracts\Tests\Fixtures\PhpDocConstants;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A PHPDoc type that reads a constant is resolved by PHPStan from its own fold. It is accepted only when
 * the extension evaluates every constant the type reads and PHPStan's fold is exactly that value.
 */
final class PhpDocConstantRuleTest extends RuleFixtureTestCase
{
    private const NEG = 'reads PhpstanContracts\Tests\Fixtures\PdcValues::NEG, which PHP evaluates to [-5 => \'a\', -4 => \'b\'] while PHPStan computes array{-5: \'a\', 0: \'b\'} from it. Write the type with the values PHP gives, as literals.';

    public function testPhpDocTypesThatReadConstants(): void
    {
        $this->assertOutcomes([
            PhpDocConstants::class => [
                'boundedByAConstant' => [],
                'keyOfATable' => [],
                'valueOfAnEnum' => [],
                'keyOfATableWithANegativeKey' => ['contracts.unsupported: ' . self::NEG],
                'constantWidenedToAFloat' => ['contracts.unsupported: reads PhpstanContracts\Tests\Fixtures\PdcValues::W, which PHP evaluates to 5.0 while PHPStan computes 5 from it. Write the type with the values PHP gives, as literals.'],
                'boundWidenedInAnInitializer' => ['contracts.unsupported: reads PhpstanContracts\Tests\Fixtures\PdcValues::SUM, which PHP evaluates to 6.0 while PHPStan computes 6 from it.'],
                'boundThatPhpCannotEvaluate' => ['contracts.unsupported: reads PhpstanContracts\Tests\Fixtures\PdcValues::BAD, whose value the extension does not take from PHPStan, and it cannot evaluate it: The initializer of PhpstanContracts\Tests\Fixtures\PdcValues::BAD takes a modulo by zero, so PHP throws a DivisionByZeroError.'],
                'boundByAConstantOfABuiltInClass' => ['contracts.unsupported: reads ReflectionMethod::IS_FINAL, whose value the extension does not take from PHPStan, and it cannot evaluate it: Constant ReflectionMethod::IS_FINAL belongs to a class built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.'],
                'valueOfAnEnumTheExtensionCannotEvaluate' => ['contracts.unsupported: reads PhpstanContracts\Tests\Fixtures\PdcPrinted::Printed, whose value the extension does not take from PHPStan, and it cannot evaluate it: The value of case PhpstanContracts\Tests\Fixtures\PdcPrinted::Printed converts a float to a string'],
                'propertyOfADataClass' => ['contracts.unsupported: ' . self::NEG],
            ],
            PdcAliased::class => [
                'pick' => ['contracts.unsupported: ' . self::NEG],
            ],
            PdcInherits::class => [
                'pick' => ['contracts.unsupported: ' . self::NEG],
            ],
        ]);
    }
}

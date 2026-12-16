<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\ExpressionTranslator;
use PhpstanContracts\Translate\InitializerInterpreter;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The built-in constants that a verified method or a contract reads only through a class constant
 * (PHP_INT_SIZE, PHP_FLOAT_DIG and the M_* math constants), and the class constant their refusals advise
 * declaring: `private const {SHORT} = {NAME};`, where {SHORT} drops the leading M_ or PHP_ unless what
 * remains starts with a digit, which a constant name cannot.
 */
final class ClassConstantAdviceTest extends TestCase
{
    private const SHORT_NAMES = [
        'PHP_INT_SIZE' => 'INT_SIZE',
        'PHP_FLOAT_DIG' => 'FLOAT_DIG',
        'M_PI' => 'PI',
        'M_E' => 'E',
        'M_LOG2E' => 'LOG2E',
        'M_LOG10E' => 'LOG10E',
        'M_LN2' => 'LN2',
        'M_LN10' => 'LN10',
        'M_PI_2' => 'PI_2',
        'M_PI_4' => 'PI_4',
        'M_1_PI' => 'M_1_PI',
        'M_2_PI' => 'M_2_PI',
        'M_2_SQRTPI' => 'M_2_SQRTPI',
        'M_SQRT2' => 'SQRT2',
        'M_SQRT1_2' => 'SQRT1_2',
        'M_LNPI' => 'LNPI',
        'M_EULER' => 'EULER',
        'M_SQRTPI' => 'SQRTPI',
        'M_SQRT3' => 'SQRT3',
    ];

    public function testTheNamesAreTheBuiltInsThatABodyDoesNotReadDirectly(): void
    {
        $bodyConstant = new ReflectionMethod(ExpressionTranslator::class, 'bodyConstant');
        $names = array_values(array_filter(
            [...array_keys(InitializerInterpreter::BUILTIN_CONSTANTS), ...array_keys(InitializerInterpreter::MATH_CONSTANTS)],
            static fn (string $name): bool => $bodyConstant->invoke(null, $name) === null,
        ));

        self::assertEqualsCanonicalizing(array_keys(self::SHORT_NAMES), $names);
        self::assertCount(19, $names);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        foreach (self::SHORT_NAMES as $name => $short) {
            yield $name => [$name, $short];
        }
    }

    #[DataProvider('names')]
    public function testTheAdvisedDeclarationParsesAndHoldsTheBuiltInValue(string $name, string $short): void
    {
        self::assertSame($short, (new ReflectionMethod(ExpressionTranslator::class, 'shortName'))->invoke(null, $name));

        $declaration = sprintf('final class Advised { private const %s = %s; }', $short, $name);
        self::assertNotNull((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $declaration));

        // The advised class constant holds exactly the built-in value.
        $holder = eval(sprintf('return new class { public const %s = \%s; };', $short, $name));
        self::assertIsObject($holder);
        self::assertSame(constant($name), constant($holder::class . '::' . $short));
    }
}

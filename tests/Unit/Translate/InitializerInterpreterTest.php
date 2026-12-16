<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\EnumCaseValue;
use PhpstanContracts\Translate\EvaluationScope;
use PhpstanContracts\Translate\InitializerInterpreter;
use PhpstanContracts\Translate\MemberSource;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\RefusalRule;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The grammar of initializers, with an in-memory program: `K::X` is 5, `K::A` is [1, 2], `K::FAIL`
 * cannot be read, `E::A` is a case.
 */
final class InitializerInterpreterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function values(): iterable
    {
        yield 'short circuit skips the right side' => ['false && K::FAIL', false];
        yield 'ternary skips the other branch' => ['true ? 1 : K::FAIL', 1];
        yield 'coalesce of a missing key' => ["K::A[9] ?? 'd'", 'd'];
        yield 'coalesce of a key of a missing element' => ["K::A[9][1] ?? 'd'", 'd'];
        yield 'negative then automatic key' => ["[-5 => 'a', 'b']", [-5 => 'a', -4 => 'b']];
        yield 'spread renumbers int keys' => ["[...[PHP_INT_MAX => 'a'], ...['b']]", [0 => 'a', 1 => 'b']];
        yield 'duplicate keys keep the first position' => ["[1 => 'a', 2 => 'b', 1 => 'c']", [1 => 'c', 2 => 'b']];
        yield 'case name' => ['E::A->name', 'A'];
        yield 'a case is truthy' => ['!E::A', false];
        yield 'math constant' => ['M_PI', M_PI];
        yield 'int size' => ['PHP_INT_SIZE', 8];
        yield 'fully qualified built-in' => ['\PHP_INT_MAX', PHP_INT_MAX];
        yield 'overflowing hex literal' => ['0x8000000000000000', 9.2233720368547758E+18];
    }

    #[DataProvider('values')]
    public function testAnAcceptedInitializerHasPhpsValue(string $code, mixed $expected): void
    {
        self::assertSame(PhpValues::canonical($expected), PhpValues::canonical(self::evaluate($code)));
    }

    /**
     * @return iterable<string, array{string, RefusalRule}>
     */
    public static function refusals(): iterable
    {
        yield 'a call' => ["strlen('a')", RefusalRule::OutsideGrammar];
        yield 'a cast' => ['(int) K::X', RefusalRule::OutsideGrammar];
        yield 'class name' => ['K::class', RefusalRule::ClassName];
        yield 'magic constant' => ['__LINE__', RefusalRule::OutsideGrammar];
        yield 'missing key' => ['K::A[9]', RefusalRule::MissingKey];
        yield 'string offset' => ["'abc'[1]", RefusalRule::StringOffset];
        yield 'key of an int under coalesce' => ['K::X[1] ?? 2', RefusalRule::OperandType];
        yield 'null key' => ["[null => 'a']", RefusalRule::NullKey];
        yield 'case key' => ["[E::A => 'a']", RefusalRule::IllegalKeyCase];
        yield 'array key' => ["[[1] => 'a']", RefusalRule::IllegalKeyArray];
        yield 'spread of an int' => ['[...K::X]', RefusalRule::SpreadOperand];
        yield 'platform constant' => ['PHP_EOL', RefusalRule::BuiltinConstant];
        yield 'nan to bool' => ['NAN ? 1 : 2', RefusalRule::NanToBool];
        yield 'invalid escape' => ['"\u{zz}"', RefusalRule::InvalidEscape];
        yield 'octal escape over 377' => ['"\400"', RefusalRule::OctalEscapeOverflow];
        yield 'nullsafe' => ['E::A?->name', RefusalRule::OutsideGrammar];
        yield 'an array over the element budget' => ['[' . implode(', ', array_fill(0, PhpValues::MAX_ARRAY_ELEMENTS + 1, '1')) . ']', RefusalRule::Budget];
        yield 'a string over the byte budget' => [sprintf("'%1\$s' . '%1\$s'", str_repeat('a', intdiv(PhpValues::MAX_STRING_BYTES, 2) + 1)), RefusalRule::Budget];
    }

    #[DataProvider('refusals')]
    public function testAnInitializerOutsideTheGrammarOrThatPhpFailsOnIsRefused(string $code, RefusalRule $rule): void
    {
        try {
            self::evaluate($code);
            self::fail('The initializer is refused.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame($rule, $refusal->rule, $refusal->getMessage());
        }
    }

    /**
     * The pinned bits of the math constants are the doubles of this PHP: a platform whose constants
     * differ fails here instead of giving another value than the one proven.
     */
    public function testTheMathConstantsAreThoseOfPhp(): void
    {
        foreach (array_keys(InitializerInterpreter::MATH_CONSTANTS) as $name) {
            self::assertSame(bin2hex(pack('E', constant($name))), bin2hex(pack('E', InitializerInterpreter::mathConstant($name))), $name);
        }
        self::assertSame(PHP_FLOAT_DIG, InitializerInterpreter::BUILTIN_CONSTANTS['PHP_FLOAT_DIG']);
        self::assertSame(PHP_INT_SIZE, InitializerInterpreter::BUILTIN_CONSTANTS['PHP_INT_SIZE']);
    }

    public function testConstantExpressionSyntaxPerContext(): void
    {
        self::assertSame(RefusalRule::InvalidConstantExpression, InitializerInterpreter::unsupportedNode(self::parse("strlen('a')"), false, 'K::C')?->rule);
        self::assertSame(RefusalRule::InvalidConstantExpression, InitializerInterpreter::unsupportedNode(self::parse('new \stdClass'), false, 'K::C')?->rule);
        self::assertNull(InitializerInterpreter::unsupportedNode(self::parse('new \stdClass'), true, 'K::C'));
        self::assertSame(RefusalRule::ConstantExpressionFrom85, InitializerInterpreter::unsupportedNode(self::parse('(int) 1'), false, 'K::C')?->rule);
        self::assertNull(InitializerInterpreter::unsupportedNode(self::parse('E::A?->value'), false, 'K::C'));
        self::assertNull(InitializerInterpreter::unsupportedNode(self::parse('__CLASS__ . __LINE__'), false, 'K::C'));
    }

    private static function evaluate(string $code): mixed
    {
        $source = new class implements MemberSource {
            public function fetch(EvaluationScope $scope, ClassConstFetch $fetch, string $subject): mixed
            {
                $name = $fetch->name instanceof \PhpParser\Node\Identifier ? $fetch->name->toString() : '';

                return match ($name) {
                    'X' => 5,
                    'A' => $fetch->class instanceof \PhpParser\Node\Name && $fetch->class->toString() === 'E' ? new EnumCaseValue('E', 'A') : [1, 2],
                    default => throw new RuntimeException('K::' . $name . ' is read'),
                };
            }

            public function caseValue(EnumCaseValue $case, string $subject): int
            {
                return 1;
            }

            public function hasNamespacedConstant(string $name): bool
            {
                return false;
            }

            public function hasUserConstant(string $name, ?string $namespace): bool
            {
                return false;
            }
        };

        return (new InitializerInterpreter($source))->evaluate(self::parse($code), new EvaluationScope('K', null, null), 'The initializer of K::C');
    }

    private static function parse(string $code): Expr
    {
        $statement = ((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $code . ';') ?? [])[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        return $statement->expr;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\CompileScope;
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
use PhpParser\Node\Stmt\Function_;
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
        yield 'an operator outside the grammar' => ["1 |> 'abs'", RefusalRule::OutsideGrammar];
        yield 'a read with an empty dim' => ['K::A[]', RefusalRule::OutsideGrammar];
        yield 'a fully qualified self' => ['\self::X', RefusalRule::OutsideGrammar];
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
     * PHP reads the unqualified keyword as the value in every namespace, so the advice writes it without a
     * backslash; a fully qualified one-segment keyword is the keyword.
     */
    public function testAKeywordOfANamespaceIsRefusedWithTheKeywordAsAdvice(): void
    {
        self::assertTrue(self::evaluate('\TRUE'));
        try {
            self::evaluate('\N\true');
            self::fail('The initializer is refused.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame(RefusalRule::BuiltinConstant, $refusal->rule);
            self::assertSame(
                'The initializer of K::C reads the constant N\true, which is not the built-in constant true: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write true to read the built-in constant.',
                $refusal->getMessage(),
            );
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
        $class = CompileScope::ClassWithParent;
        self::assertSame(RefusalRule::InvalidConstantExpression, InitializerInterpreter::unsupportedNode(self::parse("strlen('a')"), false, 'K::C', $class)?->rule);
        self::assertSame(RefusalRule::InvalidConstantExpression, InitializerInterpreter::unsupportedNode(self::parse('new \stdClass'), false, 'K::C', $class)?->rule);
        self::assertNull(InitializerInterpreter::unsupportedNode(self::parse('new \stdClass'), true, 'K::C', $class));
        self::assertSame(RefusalRule::ConstantExpressionFrom85, InitializerInterpreter::unsupportedNode(self::parse('(int) 1'), false, 'K::C', $class)?->rule);
        self::assertNull(InitializerInterpreter::unsupportedNode(self::parse('E::A?->value'), false, 'K::C', $class));
        self::assertNull(InitializerInterpreter::unsupportedNode(self::parse('__CLASS__ . __LINE__'), false, 'K::C', $class));
    }

    /**
     * What PHP 8.5.12's compiler rejects, from probes of each form in each context: the syntax pass
     * accepts a node only under the condition of its class.
     *
     * @return iterable<string, array{string, bool, CompileScope, bool}>
     */
    public static function syntax(): iterable
    {
        yield 'a read with a dim' => ['[1, 2][0]', false, CompileScope::ClassWithoutParent, true];
        yield 'a read with an empty dim' => ['[1, 2][]', false, CompileScope::ClassWithParent, false];
        yield 'an empty dim under ??' => ['[1, 2][] ?? 3', false, CompileScope::Unknown, false];
        yield 'the pipe operator' => ["1 |> 'abs'", false, CompileScope::ClassWithParent, false];
        yield 'parent::class with a parent' => ['parent::class', false, CompileScope::ClassWithParent, true];
        yield 'parent::class in a trait, a closure or the top level' => ['parent::class', false, CompileScope::Unknown, true];
        yield 'parent::class without a parent' => ['parent::class', false, CompileScope::ClassWithoutParent, false];
        yield 'PARENT::class without a parent' => ['PARENT::class', false, CompileScope::ClassWithoutParent, false];
        yield '\parent::class without a parent' => ['\parent::class', false, CompileScope::ClassWithoutParent, false];
        yield 'parent::class in a function' => ['parent::class', true, CompileScope::NoClass, false];
        yield 'self::class in a class' => ['self::class', false, CompileScope::ClassWithoutParent, true];
        yield 'self::class in a function' => ['self::class', true, CompileScope::NoClass, false];
        yield 'parent::X without a parent, an Error only at run time' => ['parent::X', false, CompileScope::ClassWithoutParent, true];
        yield '\self::X' => ['\self::X', false, CompileScope::ClassWithParent, false];
        yield 'namespace\parent::X' => ['namespace\parent::X', false, CompileScope::ClassWithParent, false];
        yield 'a qualified name ending in self' => ['Sub\self::X', false, CompileScope::ClassWithParent, true];
        yield 'static::class' => ['static::class', false, CompileScope::Unknown, false];
        yield '::class of an expression' => ['E::A::class', false, CompileScope::ClassWithParent, false];
        yield 'new static' => ['new static', true, CompileScope::ClassWithParent, false];
        yield 'new self' => ['new self', true, CompileScope::ClassWithParent, true];
        yield 'new \self' => ['new \self', true, CompileScope::ClassWithParent, false];
        yield 'new with an anonymous class' => ['new class {}', true, CompileScope::ClassWithParent, false];
        yield 'new with named arguments' => ['new K(1, a: 2)', true, CompileScope::ClassWithParent, true];
        yield 'new with an unpacked argument' => ['new K(...[1])', true, CompileScope::ClassWithParent, false];
        yield 'new with a positional argument after a named one' => ['new K(a: 1, 2)', true, CompileScope::ClassWithParent, false];
        yield 'new with a placeholder' => ['new K(...)', true, CompileScope::ClassWithParent, false];
        yield 'an array element by reference' => ['[&$x]', false, CompileScope::ClassWithParent, false];
        yield 'an interpolated string' => ['"a{$x}"', false, CompileScope::ClassWithParent, false];
        yield 'an arrow function, rejected on 8.5 too' => ['static fn () => 1', false, CompileScope::ClassWithParent, false];
        yield 'nested ternaries, which PHP accepts in a constant expression' => ['1 ? 2 : 3 ? 4 : 5', false, CompileScope::ClassWithoutParent, true];
    }

    #[DataProvider('syntax')]
    public function testTheSyntaxPassAcceptsANodeOnlyUnderTheConditionOfItsClass(string $code, bool $newAllowed, CompileScope $scope, bool $accepted): void
    {
        $refusal = InitializerInterpreter::unsupportedNode(self::parse($code), $newAllowed, 'K::C', $scope);
        if ($accepted) {
            self::assertNull($refusal, $refusal?->getMessage() ?? '');

            return;
        }
        self::assertNotNull($refusal);
        self::assertContains($refusal->rule, [RefusalRule::InvalidConstantExpression, RefusalRule::ConstantExpressionFrom85], $refusal->getMessage());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function attributeArguments(): iterable
    {
        yield 'named arguments' => ['a: 1, b: 2', true];
        yield 'an unpacked argument' => ['...[1]', false];
        yield 'a positional argument after a named one' => ['a: 1, 2', false];
        yield 'a named argument twice' => ['a: 1, a: 2', false];
    }

    #[DataProvider('attributeArguments')]
    public function testTheArgumentsOfAnAttribute(string $arguments, bool $accepted): void
    {
        $statement = ((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php #[A(' . $arguments . ')] function f() {}') ?? [])[0] ?? null;
        self::assertInstanceOf(Function_::class, $statement);
        $refusal = InitializerInterpreter::unsupportedArguments($statement->attrGroups[0]->attrs[0]->args, true, 'The attribute A');
        self::assertSame($accepted, $refusal === null, $refusal?->getMessage() ?? '');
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

            public function platformConstant(string $name): string
            {
                throw new RuntimeException('the platform constant ' . $name . ' is read');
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

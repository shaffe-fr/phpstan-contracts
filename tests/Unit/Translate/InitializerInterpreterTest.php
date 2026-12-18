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
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformConstants;
use PhpstanContracts\Translate\RefusalRule;
use PhpstanContracts\Tests\Support\MalformedUnicodeEscape;
use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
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
     * @return iterable<string, array{string|Expr, RefusalRule}>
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
        yield 'the name of the system PHP was compiled on' => ['PHP_OS', RefusalRule::BuiltinConstant];
        yield 'nan to bool' => ['NAN ? 1 : 2', RefusalRule::NanToBool];
        // Built by hand: php-parser 5.10.0 rejects "\u{zz}" before the interpreter sees it, as PHP does.
        yield 'invalid escape' => [MalformedUnicodeEscape::node(), RefusalRule::InvalidEscape];
        yield 'octal escape over 377' => ['"\400"', RefusalRule::OctalEscapeOverflow];
        yield 'nullsafe' => ['E::A?->name', RefusalRule::OutsideGrammar];
        yield 'an operator outside the grammar' => ["1 |> 'abs'", RefusalRule::OutsideGrammar];
        yield 'a read with an empty dim' => ['K::A[]', RefusalRule::OutsideGrammar];
        yield 'a fully qualified self' => ['\self::X', RefusalRule::OutsideGrammar];
        yield 'an array over the element budget' => ['[' . implode(', ', array_fill(0, PhpValues::MAX_ARRAY_ELEMENTS + 1, '1')) . ']', RefusalRule::Budget];
        yield 'a string over the byte budget' => [sprintf("'%1\$s' . '%1\$s'", str_repeat('a', intdiv(PhpValues::MAX_STRING_BYTES, 2) + 1)), RefusalRule::Budget];
    }

    #[DataProvider('refusals')]
    public function testAnInitializerOutsideTheGrammarOrThatPhpFailsOnIsRefused(string|Expr $code, RefusalRule $rule): void
    {
        try {
            self::evaluateWith(self::source(), $code instanceof Expr ? $code : self::parse($code));
            self::fail('The initializer is refused.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame($rule, $refusal->rule, $refusal->getMessage());
        }
    }

    /**
     * The hand-built node of the invalid escape case is the node php-parser 5.9.0 builds for "\u{zz}".
     * php-parser 5.10.0 rejects that code with a parse error, so the interpreter never meets the node there.
     */
    public function testTheInvalidEscapeNodeIsWhatTheParserBuildsOrThereIsNone(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        if (MalformedUnicodeEscape::parserRejects()) {
            $this->expectException(Error::class);
            $this->expectExceptionMessage(MalformedUnicodeEscape::PARSE_ERROR);
            $parser->parse('<?php "\u{zz}";');

            return;
        }
        $built = MalformedUnicodeEscape::node();
        $parsed = self::parse('"\u{zz}"');
        self::assertInstanceOf(Scalar\String_::class, $parsed);
        self::assertSame($built->value, $parsed->value);
        self::assertSame($built->getAttribute('kind'), $parsed->getAttribute('kind'));
        self::assertSame($built->getAttribute('rawValue'), $parsed->getAttribute('rawValue'));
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

    /**
     * @return iterable<string, array{string, Platform}>
     */
    public static function modelled(): iterable
    {
        foreach (PlatformConstants::names() as $name) {
            foreach (Platform::cases() as $platform) {
                yield $name . ' on ' . $platform->label() => [$name, $platform];
            }
        }
    }

    #[DataProvider('modelled')]
    public function testAConstantModelledPerPlatformHasTheValueOfThePlatformBeingProven(string $name, Platform $platform): void
    {
        $source = self::source($platform);
        self::assertSame(PlatformConstants::valueOn($name, $platform), self::evaluateWith($source, self::parse($name)));
        self::assertSame(1, count($source), 'The value is read through MemberSource::platformConstant(), which records it.');
        self::assertSame(PlatformConstants::valueOn($name, $platform), self::evaluateWith(self::source($platform), self::parse('\\' . $name)));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function platformValues(): iterable
    {
        yield 'concatenation' => ["DIRECTORY_SEPARATOR . 'tmp'", ['linux' => '/tmp', 'macos' => '/tmp', 'windows' => '\\tmp']];
        // PHP keeps the position of the first occurrence of a key and the last value.
        yield 'a key' => ["[PHP_OS_FAMILY => 1, 'Linux' => 2]", ['linux' => ['Linux' => 2], 'macos' => ['Darwin' => 1, 'Linux' => 2], 'windows' => ['Windows' => 1, 'Linux' => 2]]];
        yield 'a comparison' => ['PHP_EOL === "\r\n"', ['linux' => false, 'macos' => false, 'windows' => true]];
        yield 'a different constant on each platform' => ["PHP_OS_FAMILY === 'Windows' ? DIRECTORY_SEPARATOR : PATH_SEPARATOR", ['linux' => ':', 'macos' => ':', 'windows' => '\\']];
        yield 'the length of a line break' => ["[\"\\n\" => 1, \"\\r\\n\" => 2][PHP_EOL]", ['linux' => 1, 'macos' => 1, 'windows' => 2]];
        yield 'the library suffix' => ["'ext.' . PHP_SHLIB_SUFFIX", ['linux' => 'ext.so', 'macos' => 'ext.so', 'windows' => 'ext.dll']];
    }

    /**
     * @param array<string, mixed> $expected platform id => value
     */
    #[DataProvider('platformValues')]
    public function testEveryProductionAppliesToAPlatformValue(string $code, array $expected): void
    {
        foreach (Platform::cases() as $platform) {
            self::assertSame(PhpValues::canonical($expected[$platform->value]), PhpValues::canonical(self::evaluateWith(self::source($platform), self::parse($code))), $platform->label());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function familyRefusals(): iterable
    {
        yield 'the system PHP was compiled on' => ['PHP_OS', "The initializer of K::C reads PHP_OS, the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."];
        yield 'how PHP is started' => ['PHP_SAPI', 'The initializer of K::C reads PHP_SAPI, which depends on how PHP is started (from the command line, by PHP-FPM, by a web server module), not on the system. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.'];
        yield 'the PHP version' => ['E_ALL', 'The initializer of K::C reads E_ALL, which depends on the PHP version that runs the code, and the extension does not tell PHP versions apart. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.'];
        yield 'the build' => ['\PHP_ZTS', 'The initializer of K::C reads PHP_ZTS, which depends on how PHP was built and installed on the machine that runs the code. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.'];
        yield 'a Windows build, by prefix' => ['PHP_WINDOWS_VERSION_MAJOR', 'The initializer of K::C reads PHP_WINDOWS_VERSION_MAJOR, which depends on how PHP was built and installed on the machine that runs the code. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.'];
        yield 'another known constant' => ['LC_CTYPE', 'The initializer of K::C reads the constant LC_CTYPE, which is not part of the verified subset (supported: true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_SIZE, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, PHP_FLOAT_DIG, NAN, INF, the M_* math constants, and PHP_EOL, DIRECTORY_SEPARATOR, PATH_SEPARATOR, PHP_OS_FAMILY and PHP_SHLIB_SUFFIX, which are proven for each system of contracts.platforms). Its value can differ between PHP versions, systems or installations. Read it where the code runs and pass it in as a parameter, or compare with the constant outside the verified method.'];
        yield 'a name no constant has' => ['\php_eol', 'The initializer of K::C reads the constant php_eol, but no constant of that name is known. Fix the name: constant names are case-sensitive, except true, false and null.'];
    }

    #[DataProvider('familyRefusals')]
    public function testABuiltInConstantThatIsNotModelledIsRefusedWithTheReasonOfItsFamily(string $code, string $message): void
    {
        foreach (Platform::cases() as $platform) {
            $source = self::source($platform, known: ['LC_CTYPE']);
            $refusal = self::refusal($source, self::parse($code));
            self::assertSame(RefusalRule::BuiltinConstant, $refusal->rule);
            self::assertSame($message, $refusal->getMessage());
            self::assertSame(0, count($source), 'No platform value is read.');
        }
    }

    /**
     * Names PHP does not read as the global constant, on trees resolved as SourceFiles resolves them: PHP
     * throws an Error for each, so no platform's value is given to them.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function namesOfAnotherNamespace(): iterable
    {
        $advice = 'Write \PHP_EOL to read the built-in constant.';
        yield 'fully qualified in another namespace' => ['', '\Nope\PHP_EOL', 'Nope\PHP_EOL', $advice];
        yield 'qualified' => ['', 'Nope\PHP_EOL', 'N\Nope\PHP_EOL', $advice];
        yield 'relative' => ['', 'namespace\PHP_EOL', 'N\PHP_EOL', $advice];
        yield 'imported from another namespace' => ['use const Other\PHP_EOL;', 'PHP_EOL', 'Other\PHP_EOL', $advice];
        yield 'another modelled constant' => ['', '\Nope\PHP_OS_FAMILY', 'Nope\PHP_OS_FAMILY', 'Write \PHP_OS_FAMILY to read the built-in constant.'];
        yield 'a constant refused by family' => ['', '\Nope\PHP_OS', 'Nope\PHP_OS', "Writing \PHP_OS would read the built-in constant, which is refused too: it is the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."];
        yield 'a constant refused by family, started' => ['', 'Sub\PHP_SAPI', 'N\Sub\PHP_SAPI', 'Writing \PHP_SAPI would read the built-in constant, which is refused too: it depends on how PHP is started (from the command line, by PHP-FPM, by a web server module), not on the system. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.'];
    }

    #[DataProvider('namesOfAnotherNamespace')]
    public function testANameOfAnotherNamespaceIsNeverGivenAPlatformValue(string $imports, string $code, string $read, string $advice): void
    {
        $last = substr($read, (int) strrpos($read, '\\') + 1);
        foreach (Platform::cases() as $platform) {
            $source = self::source($platform);
            $refusal = self::refusal($source, self::parseIn('N', $imports, $code), 'N');
            self::assertSame(RefusalRule::BuiltinConstant, $refusal->rule);
            self::assertSame(sprintf(
                'The initializer of K::C reads the constant %s, which is not the built-in constant %s: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. %s',
                $read,
                $last,
                $advice,
            ), $refusal->getMessage());
            self::assertSame(0, count($source), 'No platform value is read.');
        }
    }

    /**
     * @return iterable<string, array{?string, string, string}>
     */
    public static function namesOfTheGlobalConstant(): iterable
    {
        yield 'imported under another name' => ['N', 'use const PHP_EOL as EOL;', 'EOL'];
        yield 'imported' => ['N', 'use const PHP_EOL;', 'PHP_EOL'];
        yield 'fully qualified' => ['N', '', '\PHP_EOL'];
        yield 'unqualified' => ['N', '', 'PHP_EOL'];
        yield 'relative, in the global namespace' => [null, '', 'namespace\PHP_EOL'];
    }

    #[DataProvider('namesOfTheGlobalConstant')]
    public function testANameOfTheGlobalConstantHasThePlatformValue(?string $namespace, string $imports, string $code): void
    {
        foreach (Platform::cases() as $platform) {
            $source = self::source($platform);
            self::assertSame(PlatformConstants::valueOn('PHP_EOL', $platform), self::evaluateWith($source, self::parseIn($namespace, $imports, $code), $namespace));
            self::assertSame(1, count($source));
        }
    }

    public function testAnUnqualifiedNameThatTheNamespaceDeclaresIsNotTheModelledConstant(): void
    {
        foreach (Platform::cases() as $platform) {
            $source = self::source($platform, known: ['N\PHP_EOL']);
            $refusal = self::refusal($source, self::parseIn('N', '', 'PHP_EOL'), 'N');
            self::assertSame(RefusalRule::ShadowedConstant, $refusal->rule);
            self::assertSame('The initializer of K::C reads N\PHP_EOL, which PHP reads instead of the built-in constant. Write \PHP_EOL.', $refusal->getMessage());
            self::assertSame(0, count($source));
            self::assertSame(PlatformConstants::valueOn('PHP_EOL', $platform), self::evaluateWith($source, self::parseIn('N', '', '\PHP_EOL'), 'N'));
        }
    }

    public function testAUserConstantOfAQualifiedNameKeepsTheTextOfAGlobalConstant(): void
    {
        $source = self::source(Platform::Linux, users: ['N\Nope\PHP_EOL']);
        $refusal = self::refusal($source, self::parseIn('N', '', 'Nope\PHP_EOL'), 'N');
        self::assertSame(RefusalRule::GlobalConstant, $refusal->rule);
        self::assertStringStartsWith('The initializer of K::C reads the global constant N\Nope\PHP_EOL, which is not part of the verified subset', $refusal->getMessage());
        self::assertSame(0, count($source));
    }

    private static function evaluate(string $code): mixed
    {
        return self::evaluateWith(self::source(), self::parse($code));
    }

    private static function evaluateWith(MemberSource $source, Expr $expr, ?string $namespace = null): mixed
    {
        return (new InitializerInterpreter($source))->evaluate($expr, new EvaluationScope('K', null, $namespace), 'The initializer of K::C');
    }

    private static function refusal(MemberSource $source, Expr $expr, ?string $namespace = null): ConstantRefusal
    {
        try {
            self::evaluateWith($source, $expr, $namespace);
        } catch (ConstantRefusal $refusal) {
            return $refusal;
        }
        self::fail('The initializer is refused.');
    }

    /**
     * The program of the test: `K::X` is 5, `K::A` is [1, 2], `E::A` is a case; the constants of $known
     * exist (a fully qualified name), those of $users are user constants, and a platform constant has the
     * value of $platform, each read counted.
     *
     * @param list<string> $known
     * @param list<string> $users
     */
    private static function source(?Platform $platform = null, array $known = [], array $users = []): MemberSource&\Countable
    {
        return new class ($platform, $known, $users) implements MemberSource, \Countable {
            /** @var int<0, max> the platform values read */
            private int $reads = 0;

            /**
             * @param list<string> $known
             * @param list<string> $users
             */
            public function __construct(private readonly ?Platform $platform, private readonly array $known, private readonly array $users)
            {
            }

            public function count(): int
            {
                return $this->reads;
            }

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
                return in_array($name, $this->known, true);
            }

            public function hasUserConstant(string $name, ?string $namespace): bool
            {
                return in_array($name, $this->users, true);
            }

            public function platformConstant(string $name): string
            {
                if ($this->platform === null) {
                    throw new RuntimeException('the platform constant ' . $name . ' is read outside a platform');
                }
                $this->reads++;

                return PlatformConstants::valueOn($name, $this->platform);
            }
        };
    }

    /**
     * An expression of a file in $namespace with $imports, resolved as SourceFiles resolves the files.
     */
    private static function parseIn(?string $namespace, string $imports, string $code): Expr
    {
        $source = sprintf('<?php %s %s %s;', $namespace === null ? '' : 'namespace ' . $namespace . ';', $imports, $code);
        $statements = (new NodeTraverser(new NameResolver(null, ['preserveOriginalNames' => true])))->traverse((new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? []);
        $expression = (new NodeFinder())->findFirstInstanceOf($statements, Expression::class);
        self::assertInstanceOf(Expression::class, $expression);

        return $expression->expr;
    }

    private static function parse(string $code): Expr
    {
        $statement = ((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $code . ';') ?? [])[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        return $statement->expr;
    }
}

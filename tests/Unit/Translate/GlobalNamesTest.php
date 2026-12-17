<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\GlobalNames;
use PhpstanContracts\Translate\Lookups;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The name rule against what PHP reads: names of method bodies and initializers come name-resolved, as
 * SourceFiles and PHPStan resolve them, and names of contract strings come as written. N declares none
 * of the names; the Shadowing namespace of the fixtures declares PHP_INT_MAX, NAN, strlen() and
 * in_array(), which PHPStan's reflection finds through the autoload-dev classmap of composer.json.
 */
final class GlobalNamesTest extends PHPStanTestCase
{
    private const SHADOWING = 'PhpstanContracts\Tests\Fixtures\Shadowing';

    private Lookups $lookups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new Lookups(self::createReflectionProvider());
    }

    /**
     * @return iterable<string, array{Name, ?string, ?string, string}>
     */
    public static function globalNames(): iterable
    {
        // Resolved trees in N (E33): PHP reads the global constant for the first four, a constant of a
        // namespace for the others.
        yield 'fully qualified' => [self::resolved('N', '', '\PHP_EOL'), 'N', 'PHP_EOL', 'PHP_EOL'];
        yield 'unqualified' => [self::resolved('N', '', 'PHP_EOL'), 'N', 'PHP_EOL', 'PHP_EOL'];
        yield 'imported under another name' => [self::resolved('N', 'use const PHP_EOL as EOL;', 'EOL'), 'N', 'PHP_EOL', 'PHP_EOL'];
        yield 'imported' => [self::resolved('N', 'use const PHP_EOL;', 'PHP_EOL'), 'N', 'PHP_EOL', 'PHP_EOL'];
        yield 'fully qualified in another namespace' => [self::resolved('N', '', '\Nope\PHP_EOL'), 'N', null, 'Nope\PHP_EOL'];
        yield 'qualified' => [self::resolved('N', '', 'Nope\PHP_EOL'), 'N', null, 'N\Nope\PHP_EOL'];
        yield 'relative' => [self::resolved('N', '', 'namespace\PHP_EOL'), 'N', null, 'N\PHP_EOL'];
        yield 'imported from another namespace' => [self::resolved('N', 'use const Other\PHP_EOL;', 'PHP_EOL'), 'N', null, 'Other\PHP_EOL'];
        // Resolved trees in the global namespace.
        yield 'relative, global namespace' => [self::resolved(null, '', 'namespace\PHP_EOL'), null, 'PHP_EOL', 'PHP_EOL'];
        yield 'qualified, global namespace' => [self::resolved(null, '', 'Nope\PHP_EOL'), null, null, 'Nope\PHP_EOL'];
        yield 'unqualified, global namespace' => [self::resolved(null, '', 'PHP_EOL'), null, 'PHP_EOL', 'PHP_EOL'];
        // Contract strings, as written (E35).
        foreach (['N' => 'N\\', '' => '', 'null' => ''] as $label => $prefix) {
            $namespace = $label === 'null' ? null : $label;
            $where = $label === 'N' ? ' in N' : ' in the global namespace (' . ($label === 'null' ? 'null' : "''") . ')';
            yield 'written fully qualified' . $where => [self::written('\PHP_INT_MAX'), $namespace, 'PHP_INT_MAX', 'PHP_INT_MAX'];
            yield 'written unqualified' . $where => [self::written('PHP_INT_MAX'), $namespace, 'PHP_INT_MAX', 'PHP_INT_MAX'];
            yield 'written relative' . $where => [self::written('namespace\PHP_INT_MAX'), $namespace, $label === 'N' ? null : 'PHP_INT_MAX', $prefix . 'PHP_INT_MAX'];
            yield 'written relative of two segments' . $where => [self::written('namespace\Sub\PHP_INT_MAX'), $namespace, null, $prefix . 'Sub\PHP_INT_MAX'];
            yield 'written qualified' . $where => [self::written('Nope\PHP_INT_MAX'), $namespace, null, $prefix . 'Nope\PHP_INT_MAX'];
            yield 'written fully qualified in another namespace' . $where => [self::written('\Nope\PHP_INT_MAX'), $namespace, null, 'Nope\PHP_INT_MAX'];
            yield 'written relative function' . $where => [self::written('namespace\strlen($s)'), $namespace, $label === 'N' ? null : 'strlen', $prefix . 'strlen'];
        }
    }

    #[DataProvider('globalNames')]
    public function testGlobalNameAndResolvedName(Name $name, ?string $namespace, ?string $global, string $resolved): void
    {
        self::assertSame($global, GlobalNames::globalName($name, $namespace));
        self::assertSame($resolved, GlobalNames::resolvedName($name, $namespace));
    }

    /**
     * @return iterable<string, array{Name, ?string, bool}>
     */
    public static function globalConstants(): iterable
    {
        yield 'unqualified, shadowed' => [self::resolved(self::SHADOWING, '', 'PHP_INT_MAX'), self::SHADOWING, false];
        yield 'fully qualified next to a shadowing constant' => [self::resolved(self::SHADOWING, '', '\PHP_INT_MAX'), self::SHADOWING, true];
        yield 'unqualified, not declared by the namespace' => [self::resolved(self::SHADOWING, '', 'PHP_INT_MIN'), self::SHADOWING, true];
        yield 'written unqualified, shadowed' => [self::written('NAN'), self::SHADOWING, false];
        yield 'written relative next to a shadowing constant' => [self::written('namespace\PHP_INT_MAX'), self::SHADOWING, false];
        yield 'unqualified in N' => [self::resolved('N', '', 'PHP_INT_MAX'), 'N', true];
        yield 'written relative in N' => [self::written('namespace\PHP_INT_MAX'), 'N', false];
        yield 'written relative in the global namespace' => [self::written('namespace\PHP_INT_MAX'), null, true];
        yield 'fully qualified in another namespace' => [self::written('\Nope\PHP_INT_MAX'), 'N', false];
        yield 'written qualified in the global namespace' => [self::written('Nope\PHP_INT_MAX'), null, false];
    }

    #[DataProvider('globalConstants')]
    public function testIsGlobalConstant(Name $name, ?string $namespace, bool $global): void
    {
        self::assertSame($global, GlobalNames::isGlobalConstant($this->lookups, $namespace, $name));
    }

    /**
     * @return iterable<string, array{Name, ?string, ?string}>
     */
    public static function globalFunctions(): iterable
    {
        foreach (['N' => 'N', 'the global namespace' => null] as $where => $namespace) {
            yield 'fully qualified in another namespace, in ' . $where => [self::resolved($namespace, '', '\Nope\in_array($a, [1], true)'), $namespace, null];
            yield 'written fully qualified in another namespace, in ' . $where => [self::written('\Nope\in_array($a, [1], true)'), $namespace, null];
            yield 'written qualified, in ' . $where => [self::written('Nope\in_array($a, [1], true)'), $namespace, null];
            yield 'fully qualified, in ' . $where => [self::written('\in_array($a, [1], true)'), $namespace, 'in_array'];
            yield 'upper case, in ' . $where => [self::written('IN_ARRAY($a, [1], true)'), $namespace, 'in_array'];
        }
        yield 'written relative in N' => [self::written('namespace\strlen($s)'), 'N', null];
        yield 'written relative in the global namespace' => [self::written('namespace\strlen($s)'), null, 'strlen'];
        yield 'unqualified, shadowed' => [self::resolved(self::SHADOWING, '', 'in_array($a, [1], true)'), self::SHADOWING, null];
        yield 'fully qualified next to a shadowing function' => [self::resolved(self::SHADOWING, '', '\in_array($a, [1], true)'), self::SHADOWING, 'in_array'];
        yield 'written unqualified, shadowed' => [self::written('strlen($s)'), self::SHADOWING, null];
        yield 'written relative next to a shadowing function' => [self::written('namespace\in_array($a, [1], true)'), self::SHADOWING, null];
    }

    #[DataProvider('globalFunctions')]
    public function testIsGlobalFunctionAndGlobalFunction(Name $name, ?string $namespace, ?string $function): void
    {
        self::assertSame($function !== null, GlobalNames::isGlobalFunction($this->lookups, $namespace, $name));
        self::assertSame($function, GlobalNames::globalFunction($this->lookups, $namespace, $name));
    }

    /**
     * @return iterable<string, array{Name, ?string, ?string}>
     */
    public static function keywords(): iterable
    {
        foreach (['N' => 'N', 'the global namespace' => null] as $where => $namespace) {
            yield 'true, in ' . $where => [self::written('true'), $namespace, 'true'];
            yield 'FALSE, in ' . $where => [self::written('FALSE'), $namespace, 'false'];
            yield '\null, in ' . $where => [self::written('\null'), $namespace, 'null'];
            yield '\TRUE, in ' . $where => [self::written('\TRUE'), $namespace, 'true'];
            yield 'PHP_EOL, in ' . $where => [self::written('PHP_EOL'), $namespace, null];
        }
        // PHP reads these as constants of a namespace (E36).
        yield 'relative in N' => [self::written('namespace\true'), 'N', null];
        yield 'qualified in N' => [self::written('Sub\true'), 'N', null];
        yield 'fully qualified in N' => [self::written('\N\true'), 'N', null];
        yield 'resolved relative in N' => [self::resolved('N', '', 'namespace\true'), 'N', null];
        yield 'relative in the global namespace' => [self::written('namespace\true'), null, 'true'];
        yield "relative in the global namespace ('')" => [self::written('namespace\true'), '', 'true'];
    }

    #[DataProvider('keywords')]
    public function testKeyword(Name $name, ?string $namespace, ?string $keyword): void
    {
        self::assertSame($keyword, GlobalNames::keyword($name, $namespace));
    }

    /**
     * @return iterable<string, array{Name, ?string, ?string}>
     */
    public static function builtinLasts(): iterable
    {
        yield 'a built-in constant' => [self::resolved('N', '', '\Nope\PHP_INT_MAX'), 'N', 'PHP_INT_MAX'];
        yield 'a math constant' => [self::resolved('N', '', '\Nope\M_PI'), 'N', 'M_PI'];
        yield 'a qualified name ending in a built-in constant' => [self::resolved('N', '', 'Sub\INF'), 'N', 'INF'];
        yield 'a relative name ending in a built-in constant' => [self::written('namespace\PHP_INT_MAX'), 'N', 'PHP_INT_MAX'];
        yield 'a relative keyword' => [self::written('namespace\TRUE'), 'N', 'true'];
        yield 'a qualified keyword' => [self::written('Sub\null'), 'N', 'null'];
        yield 'a resolved relative keyword' => [self::resolved('N', '', 'namespace\false'), 'N', 'false'];
        yield 'a constant modelled per platform' => [self::resolved('N', '', '\Nope\PHP_EOL'), 'N', 'PHP_EOL'];
        yield 'a qualified name ending in a constant modelled per platform' => [self::resolved('N', '', 'Nope\PHP_OS_FAMILY'), 'N', 'PHP_OS_FAMILY'];
        yield 'a relative name ending in a constant modelled per platform' => [self::written('namespace\DIRECTORY_SEPARATOR'), 'N', 'DIRECTORY_SEPARATOR'];
        yield 'a name imported from another namespace' => [self::resolved('N', 'use const Other\PHP_EOL;', 'PHP_EOL'), 'N', 'PHP_EOL'];
        yield 'a constant refused by family' => [self::resolved('N', '', '\Nope\PHP_OS'), 'N', 'PHP_OS'];
        yield 'a constant refused by its prefix' => [self::resolved('N', '', '\Nope\PHP_WINDOWS_VERSION_MAJOR'), 'N', 'PHP_WINDOWS_VERSION_MAJOR'];
        yield 'a constant modelled per platform, read globally' => [self::resolved('N', 'use const PHP_EOL as EOL;', 'EOL'), 'N', null];
        yield 'a name that ends in none of these' => [self::resolved('N', '', '\Nope\FOO'), 'N', null];
        yield 'the built-in constant itself' => [self::resolved('N', '', '\PHP_INT_MAX'), 'N', null];
        yield 'an unqualified built-in constant' => [self::written('PHP_INT_MAX'), 'N', null];
        yield 'a relative name in the global namespace' => [self::written('namespace\PHP_INT_MAX'), null, null];
        yield 'a built-in constant in another case' => [self::resolved('N', '', '\Nope\php_int_max'), 'N', null];
    }

    #[DataProvider('builtinLasts')]
    public function testBuiltinLast(Name $name, ?string $namespace, ?string $last): void
    {
        self::assertSame($last, GlobalNames::builtinLast($name, $namespace));
    }

    /**
     * @return iterable<string, array{Name, ?string, ?string}>
     */
    public static function shadowCandidates(): iterable
    {
        yield 'unqualified constant' => [self::resolved('N', '', 'PHP_EOL'), 'N', 'N\PHP_EOL'];
        yield 'unqualified function' => [self::resolved('N', '', 'in_array($a, [1], true)'), 'N', 'N\in_array'];
        yield 'written unqualified' => [self::written('PHP_EOL'), 'N', 'N\PHP_EOL'];
        yield 'unqualified, global namespace (null)' => [self::written('PHP_EOL'), null, null];
        yield "unqualified, global namespace ('')" => [self::written('in_array($a, [1], true)'), '', null];
        yield 'fully qualified' => [self::written('\PHP_EOL'), 'N', null];
        yield 'qualified' => [self::written('Sub\PHP_EOL'), 'N', null];
        yield 'relative' => [self::written('namespace\PHP_EOL'), 'N', null];
        yield 'fully qualified in the namespace' => [self::written('\N\PHP_EOL'), 'N', null];
    }

    #[DataProvider('shadowCandidates')]
    public function testShadowCandidate(Name $name, ?string $namespace, ?string $candidate): void
    {
        self::assertSame($candidate, GlobalNames::shadowCandidate($name, $namespace));
    }

    /**
     * @return iterable<string, array{Name, ?string, ?string}>
     */
    public static function relativeClasses(): iterable
    {
        yield 'relative in N' => [self::writtenClass('namespace\Lim'), 'N', 'N\Lim'];
        yield 'relative in the global namespace' => [self::writtenClass('namespace\Lim'), null, 'Lim'];
        yield "relative in the global namespace ('')" => [self::writtenClass('namespace\Lim'), '', 'Lim'];
        yield 'relative of two segments' => [self::writtenClass('namespace\Sub\Lim'), 'N', 'N\Sub\Lim'];
        yield 'short' => [self::writtenClass('Lim'), 'N', null];
        yield 'fully qualified' => [self::writtenClass('\Lim'), 'N', null];
        yield 'qualified' => [self::writtenClass('Sub\Lim'), 'N', null];
    }

    #[DataProvider('relativeClasses')]
    public function testRelativeClass(Name $name, ?string $namespace, ?string $class): void
    {
        self::assertSame($class, GlobalNames::relativeClass($name, $namespace));
    }

    /**
     * @return iterable<string, array{Name, bool}>
     */
    public static function specialClasses(): iterable
    {
        foreach (['\self', '\STATIC', '\parent', 'namespace\self', 'namespace\static'] as $written) {
            yield $written => [self::writtenClass($written), true];
        }
        foreach (['self', 'static', 'parent', '\Scratch\self', 'Sub\self'] as $written) {
            yield $written => [self::writtenClass($written), false];
        }
    }

    #[DataProvider('specialClasses')]
    public function testMisqualifiedSpecialClass(Name $name, bool $misqualified): void
    {
        self::assertSame($misqualified, GlobalNames::misqualifiedSpecialClass($name));
    }

    /**
     * @return iterable<string, array{Name, ?string}>
     */
    public static function fullyQualifiedClasses(): iterable
    {
        yield '\Lim' => [self::writtenClass('\Lim'), 'Lim'];
        yield '\N\Sub\Lim' => [self::writtenClass('\N\Sub\Lim'), 'N\Sub\Lim'];
        yield '\self' => [self::writtenClass('\self'), null];
        yield '\Static' => [self::writtenClass('\Static'), null];
        yield 'Lim' => [self::writtenClass('Lim'), null];
        yield 'Sub\Lim' => [self::writtenClass('Sub\Lim'), null];
        yield 'namespace\Lim' => [self::writtenClass('namespace\Lim'), null];
    }

    #[DataProvider('fullyQualifiedClasses')]
    public function testFullyQualifiedClass(Name $name, ?string $class): void
    {
        self::assertSame($class, GlobalNames::fullyQualifiedClass($name));
    }

    /**
     * The name of the constant or function that $expression reads, in a file of that namespace with
     * those imports, resolved as SourceFiles resolves a file.
     */
    private static function resolved(?string $namespace, string $imports, string $expression): Name
    {
        $code = sprintf('<?php %s %s return %s;', $namespace === null ? '' : 'namespace ' . $namespace . ';', $imports, $expression);
        $statements = (new NodeTraverser(new NameResolver(null, ['preserveOriginalNames' => true])))->traverse(self::parse($code));

        return self::nameOf($statements);
    }

    /**
     * The name of the constant or function that $expression reads, as a contract string holds it.
     */
    private static function written(string $expression): Name
    {
        return self::nameOf(self::parse('<?php ' . $expression . ';'));
    }

    private static function writtenClass(string $class): Name
    {
        $fetch = (new NodeFinder())->findFirstInstanceOf(self::parse('<?php ' . $class . '::X;'), ClassConstFetch::class);
        self::assertInstanceOf(ClassConstFetch::class, $fetch);
        self::assertInstanceOf(Name::class, $fetch->class);

        return $fetch->class;
    }

    /**
     * @param array<Node> $statements
     */
    private static function nameOf(array $statements): Name
    {
        $node = (new NodeFinder())->findFirst($statements, static fn (Node $node): bool => $node instanceof ConstFetch || $node instanceof FuncCall);
        self::assertTrue($node instanceof ConstFetch || $node instanceof FuncCall);
        self::assertInstanceOf(Name::class, $node->name);

        return $node->name;
    }

    /**
     * @return array<Node>
     */
    private static function parse(string $code): array
    {
        return (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
    }
}

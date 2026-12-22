<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;

/**
 * The memo discipline, kept structurally: a result that outlives one encoding is stored by
 * {@see \PhpstanContracts\Translate\Lookups::remember()}, which keeps a result that read a platform value
 * for that platform only. So no other state of the translation may outlive an encoding: a service keeps
 * no memo of its own, no code writes a static property or a static variable or changes a parsed tree
 * that every encoding shares, and a broad catch lets a bug check through. Each exception is on the
 * allow-list with why it cannot depend on the platform.
 *
 * The long-lived classes are the services of extension.neon and the classes of the objects they keep.
 * Every other class whose state can change is created for one encoding and is listed in PER_ENCODING.
 * The test matches syntax, so it is a tripwire, not a proof: LookupsPlatformTest checks remember() itself.
 */
final class MemoDisciplineTest extends TestCase
{
    private const DIRECTORIES = ['Translate', 'Rule', 'Report', 'Smt', 'Contract'];

    /** The classes whose objects are made for one encoding, or for one step of it, and kept by no long-lived object. */
    private const PER_ENCODING = [
        'PhpstanContracts\Translate\Encoding',
        'PhpstanContracts\Translate\ExpressionTranslator',
        'PhpstanContracts\Translate\Induction',
        'PhpstanContracts\Translate\InlinedReturns',
        'PhpstanContracts\Translate\IntervalFacts',
        'PhpstanContracts\Translate\IntervalProver',
        'PhpstanContracts\Translate\MapKeys',
        'PhpstanContracts\Translate\MethodInliner',
        'PhpstanContracts\Translate\NameContext',
        'PhpstanContracts\Translate\NullVariables',
        'PhpstanContracts\Translate\StatementTranslator',
        'PhpstanContracts\Translate\ThrowPolicy',
    ];

    /** The state kept outside Lookups::remember(), with why it cannot depend on the platform. */
    private const ALLOWED = [
        'PhpstanContracts\Translate\ConstantEvaluator::$files' => 'parses keyed by the contents of the file, which describe the files of the analysing machine',
        'PhpstanContracts\Translate\SourceFiles::$parsed' => 'parses keyed by the contents and stat() of the file, which describe the files of the analysing machine',
        'PhpstanContracts\Translate\SourceFiles::$sizes' => 'the sizes of the parses kept, keyed by the contents of the file',
        'PhpstanContracts\Translate\SourceFiles::$keys' => 'the contents keys of the files, from stat(), which describe the files of the analysing machine',
        'PhpstanContracts\Translate\ConstantEvaluator::$stack' => 'in-progress state; it shapes only refusals that are never stored',
        'PhpstanContracts\Translate\ConstantEvaluator::$touched' => 'in-progress state, emptied when the evaluation that filled it ends',
        'PhpstanContracts\Translate\ConstantEvaluator::$heights' => 'in-progress state, emptied when the evaluation that filled it ends; it shapes only the stack-guard refusal, which is never stored',
        'PhpstanContracts\Translate\TypeMapper::$building' => 'in-progress state, emptied when the record that filled it is built; it shapes only the recursion rejection, which is never stored',
        'PhpstanContracts\Translate\TypeMapper::$nesting' => 'in-progress state, restored when the type that raised it is mapped and reset to 0 while a record is built; it decides only whether a date is accepted, which does not depend on the platform',
        'PhpstanContracts\Translate\TypeMapper::$calleeParameter' => 'in-progress state, set only while the parameter type of a called method is mapped and restored after it; it decides only whether an object shape is accepted, and the records that are memoized map their properties as inputs whatever its value',
        'PhpstanContracts\Translate\FileCheck::$edgesInProgress' => 'in-progress state, emptied when the edges that filled it are computed',
        'PhpstanContracts\Translate\InitializerInterpreter::$nodes' => 'the node counter of the evaluation budget; its refusal depends only on the text of the initializer, so it is the same on every platform',
        'PhpstanContracts\Translate\TypeMapper::$recursion' => 'the latest rejection of the mapping in progress, set when it is thrown and compared by identity with the rejection caught, so a value of an earlier mapping never matches',
        'PhpstanContracts\Translate\TypeMapper::$restrictedInt' => 'the latest rejection of the mapping in progress, set when it is thrown and compared by identity with the rejection caught, so a value of an earlier mapping never matches',
        'PhpstanContracts\Translate\ConstantEvaluator::$fileCheck' => 'a collaborator created on first use',
        'PhpstanContracts\Translate\ConstantEvaluator::$phpDoc' => 'a mode flag, restored in a finally when the PHPDoc evaluation ends',
        'PhpstanContracts\Translate\ConstantEvaluator::$coverage' => 'coverage counters of the differential test, which the translation never reads',
        'PhpstanContracts\Translate\FileCheck::$coverage' => 'coverage counters of the differential test, which the translation never reads',
        'PhpstanContracts\Translate\InitializerInterpreter::$coverage' => 'coverage counters of the differential test, which the translation never reads',
        'PhpstanContracts\Translate\FileCheck::$builtinConstants' => 'check 12 names the constants that PHP already defines: a refusal that never becomes a proof; the extensions of the analysing PHP are assumed to be those of production, as for PHPStan\'s own reflection',
        'PhpstanContracts\Translate\Lookups::$platform' => 'the platform of the encoding in progress, restored in a finally',
        'PhpstanContracts\Translate\Lookups::$frame' => 'what the computation in progress reads',
        'PhpstanContracts\Translate\Lookups::$enclosing' => 'the frames of the computations in progress',
        'PhpstanContracts\Translate\Lookups::$memos' => 'the memo store of remember(), which keys a result that read a platform value by platform',
    ];

    private const MUTABLE_CONTAINERS = ['ArrayObject', 'ArrayIterator', 'SplObjectStorage', 'WeakMap', 'SplFixedArray', 'SplDoublyLinkedList', 'SplHeap', 'SplPriorityQueue', 'stdClass'];

    private const BROAD_CATCHES = ['throwable', 'exception', 'logicexception'];

    private const INVARIANT_VIOLATION = 'PhpstanContracts\Exception\InvariantViolation';

    /** The values a read-only visitor may return: they decide what is visited, not what the tree holds. */
    private const VISIT_CONSTANTS = ['DONT_TRAVERSE_CHILDREN', 'STOP_TRAVERSAL', 'DONT_TRAVERSE_CURRENT_AND_CHILDREN'];

    private const VISITOR_METHODS = ['beforetraverse', 'enternode', 'leavenode', 'aftertraverse'];

    private const FIXTURE_SERVICES = ['Fixture\Service', 'Fixture\Other'];

    private const FIXTURE_PER_ENCODING = ['Fixture\Encoding'];

    public function testTheTranslationKeepsNoStateOutsideLookups(): void
    {
        $codes = [];
        foreach (self::DIRECTORIES as $directory) {
            $root = dirname(__DIR__, 3) . '/src/' . $directory;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $codes[] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        [$hits, $mutable] = self::analyse($codes, self::services(), self::PER_ENCODING);

        $unexpected = array_values(array_filter($hits, static fn (string $hit): bool => !isset(self::ALLOWED[strtok($hit, ' ')])));
        self::assertSame([], $unexpected, 'Keep a result across methods with Lookups::remember(), or add the state to the allow-list with why it cannot depend on the platform.');

        $used = array_map(static fn (string $hit): string => (string) strtok($hit, ' '), $hits);
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), $used)), 'An entry of the allow-list no longer has a hit: remove it.');
        self::assertSame([], array_values(array_diff(self::PER_ENCODING, $mutable)), 'A class of PER_ENCODING has no state that can change, or no longer exists: remove it.');
    }

    public function testTheServicesAreReadFromTheExtensionConfiguration(): void
    {
        $services = self::services();

        foreach (['PhpstanContracts\Translate\Lookups', 'PhpstanContracts\Translate\ConstantEvaluator', 'PhpstanContracts\Translate\TypeMapper', 'PhpstanContracts\Rule\VerifyContractRule', 'PhpstanContracts\Solver\ProofCache'] as $service) {
            self::assertContains($service, $services);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenForms(): iterable
    {
        yield 'a memo written by a service' => [
            'final class Service { private array $memo = []; public function get(string $k): int { $this->memo[$k] = 1; return 1; } }',
            'Fixture\Service::$memo is written outside the constructor',
        ];
        yield 'a memo filled with ??=' => [
            'final class Service { private ?int $memo = null; public function get(): int { return $this->memo ??= 1; } }',
            'Fixture\Service::$memo is written outside the constructor',
        ];
        yield 'a counter incremented' => [
            'final class Service { private int $calls = 0; public function call(): void { ++$this->calls; } }',
            'Fixture\Service::$calls is written outside the constructor',
        ];
        yield 'an entry unset' => [
            'final class Service { private array $memo = []; public function forget(string $k): void { unset($this->memo[$k]); } }',
            'Fixture\Service::$memo is written outside the constructor',
        ];
        yield 'a property passed by reference' => [
            'final class Service { private array $stack = []; public function pop(): mixed { return array_pop($this->stack); } }',
            'Fixture\Service::$stack is written outside the constructor',
        ];
        yield 'a property written through a kept object' => [
            'final class Service { public function __construct(private readonly Kept $kept) {} public function note(): void { $this->kept->seen[] = 1; } } final class Kept { public array $seen = []; }',
            'Fixture\Kept::$seen can be written from outside the class',
        ];
        yield 'a static property written' => [
            'final class Helper { private static array $seen = []; public static function see(string $k): void { self::$seen[$k] = true; } }',
            'Fixture\Helper::$seen is a static property written in Fixture\Helper::see',
        ];
        yield 'a static variable' => [
            'final class Helper { public static function count(): int { static $calls = 0; return ++$calls; } }',
            'Fixture\Helper::count declares a static variable',
        ];
        yield 'a readonly mutable container' => [
            'final class Service { public function __construct(private readonly \ArrayObject $cache) {} }',
            'Fixture\Service::$cache has the type ArrayObject, whose contents can change',
        ];
        yield 'a property with no type' => [
            'final class Service { private $cache; }',
            'Fixture\Service::$cache has no type, so it can hold an object whose contents can change',
        ];
        yield 'a property of one encoding kept by a service' => [
            'final class Service { public function __construct(private readonly Encoding $encoding) {} }',
            'Fixture\Service::$encoding holds a Fixture\Encoding, which is made for one encoding',
        ];
        yield 'a class whose state can change, neither long-lived nor per encoding' => [
            'final class Loose { private int $n = 0; public function bump(): void { $this->n++; } }',
            'Fixture\Loose has state that can change, and is neither a service nor in PER_ENCODING',
        ];
        yield 'setAttribute on a node received' => [
            'final class Helper { public static function mark(\PhpParser\Node $node): void { $node->setAttribute("seen", true); } }',
            'Fixture\Helper::mark writes an attribute of a node it did not create',
        ];
        yield 'setAttributes on a node received' => [
            'final class Helper { public static function mark(\PhpParser\Node $node): void { $node->setAttributes([]); } }',
            'Fixture\Helper::mark writes an attribute of a node it did not create',
        ];
        yield 'a replacing visitor over a tree received' => [
            'final class Helper { public static function walk(array $nodes): array { return (new \PhpParser\NodeTraverser(new class extends \PhpParser\NodeVisitorAbstract { public function leaveNode(\PhpParser\Node $node): ?\PhpParser\Node { return new \PhpParser\Node\Name("x"); } }))->traverse($nodes); } }',
            'Fixture\Helper::walk traverses a tree it did not create with a visitor that can change it',
        ];
        yield 'a visitor writing a visited node over a tree received' => [
            'final class Helper { public static function walk(array $nodes): void { $traverser = new \PhpParser\NodeTraverser(); $traverser->addVisitor(new class extends \PhpParser\NodeVisitorAbstract { public function enterNode(\PhpParser\Node $node): null { $node->name = null; return null; } }); $traverser->traverse($nodes); } }',
            'Fixture\Helper::walk traverses a tree it did not create with a visitor that can change it',
        ];
        yield 'a visitor removing nodes from a tree received' => [
            'final class Helper { public static function walk(array $nodes): void { (new \PhpParser\NodeTraverser(new class extends \PhpParser\NodeVisitorAbstract { public function leaveNode(\PhpParser\Node $node): int { return \PhpParser\NodeVisitor::REMOVE_NODE; } }))->traverse($nodes); } }',
            'Fixture\Helper::walk traverses a tree it did not create with a visitor that can change it',
        ];
        yield 'NameResolver over a tree received' => [
            'final class Helper { public static function resolve(array $nodes): array { return (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\NameResolver()))->traverse($nodes); } }',
            'Fixture\Helper::resolve traverses a tree it did not create with a visitor that can change it',
        ];
        yield 'a catch of Throwable with no rethrow' => [
            'final class Helper { public static function run(callable $f): mixed { try { return $f(); } catch (\Throwable $e) { return null; } } }',
            'Fixture\Helper::run catches Throwable without rethrowing InvariantViolation first',
        ];
        yield 'a catch of Exception with no rethrow' => [
            'final class Helper { public static function run(callable $f): mixed { try { return $f(); } catch (\Exception) { return null; } } }',
            'Fixture\Helper::run catches Exception without rethrowing InvariantViolation first',
        ];
        yield 'a rethrow clause after the broad one' => [
            'final class Helper { public static function run(callable $f): mixed { try { return $f(); } catch (\LogicException $e) { return null; } catch (\PhpstanContracts\Exception\InvariantViolation $v) { throw $v; } } }',
            'Fixture\Helper::run catches LogicException without rethrowing InvariantViolation first',
        ];
        yield 'a rethrow clause that does more than rethrow' => [
            'final class Helper { public static function run(callable $f): mixed { try { return $f(); } catch (\PhpstanContracts\Exception\InvariantViolation $v) { echo "x"; throw $v; } catch (\Throwable $e) { return null; } } }',
            'Fixture\Helper::run catches Throwable without rethrowing InvariantViolation first',
        ];
    }

    #[DataProvider('forbiddenForms')]
    public function testEachForbiddenFormIsFound(string $code, string $hit): void
    {
        self::assertSame([$hit], self::fixtureHits($code));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedForms(): iterable
    {
        yield 'writes in the constructor' => ['final class Service { private array $table; private int $n; public function __construct() { $this->table = []; $this->table["a"] = 1; $this->n = 0; } }'];
        yield 'a readonly property holding another service' => ['final class Service { public function __construct(private readonly Other $other) {} }'];
        yield 'state of a class made for one encoding' => ['final class Service { public function encode(): int { $encoding = new Encoding(); $encoding->bump(); return 1; } }'];
        yield 'setAttributes on a node created in the function' => ['final class Helper { public static function literal(\PhpParser\Node $at, bool $int): \PhpParser\Node { $node = $int ? new \PhpParser\Node\Scalar\Int_(1) : new \PhpParser\Node\Scalar\String_("a"); $node->setAttributes($at->getAttributes()); $other = match (true) { $int => new \PhpParser\Node\Scalar\Int_(2), default => new \PhpParser\Node\Scalar\Float_(1.5) }; $other->setAttribute("exact", true); (new \PhpParser\Node\Scalar\Int_(3))->setAttribute("x", 1); return $node; } }'];
        yield 'a read-only visitor' => ['final class Helper { public static function found(array $nodes): bool { $traverser = new \PhpParser\NodeTraverser(); $visitor = new class extends \PhpParser\NodeVisitorAbstract { public bool $found = false; public function enterNode(\PhpParser\Node $node): ?int { if ($node instanceof \PhpParser\Node\Expr\Yield_) { $this->found = true; return \PhpParser\NodeVisitor::STOP_TRAVERSAL; } return null; } }; $traverser->addVisitor($visitor); $traverser->traverse($nodes); return $visitor->found; } }'];
        yield 'a replacing visitor over a cloned tree' => ['final class Helper { public static function written(\PhpParser\Node\Expr $call): array { $copy = (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\CloningVisitor()))->traverse([$call]); $copy = (new \PhpParser\NodeTraverser(new class extends \PhpParser\NodeVisitorAbstract { public function leaveNode(\PhpParser\Node $node): ?\PhpParser\Node { return $node instanceof \PhpParser\Node\Name ? new \PhpParser\Node\Name("x") : null; } }))->traverse($copy); return $copy; } }'];
        yield 'NameResolver over a tree just parsed' => ['final class Helper { public function __construct(private readonly \PhpParser\Parser $parser) {} public function parse(string $code): array { return (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\NameResolver()))->traverse($this->parser->parse($code) ?? []); } }'];
        yield 'a catch of the parser Error' => ['final class Helper { public static function run(callable $f): mixed { try { return $f(); } catch (\PhpParser\Error $e) { return null; } } }'];
        yield 'a catch of Throwable after the rethrow clause' => ['final class Helper { public static function run(callable $f): mixed { try { return $f(); } catch (\PhpstanContracts\Exception\InvariantViolation $v) { throw $v; } catch (\Throwable $e) { return null; } } }'];
    }

    #[DataProvider('allowedForms')]
    public function testEachAllowedFormPasses(string $code): void
    {
        self::assertSame([], self::fixtureHits($code));
    }

    /**
     * @return list<string>
     */
    private static function fixtureHits(string $code): array
    {
        $support = "<?php\nnamespace Fixture;\nfinal class Other { public function __construct(private readonly int \$limit = 1) {} }\nfinal class Encoding { private int \$n = 0; public function bump(): void { \$this->n++; } }\n";

        return self::analyse(["<?php\nnamespace Fixture;\n" . $code . "\n", $support], self::FIXTURE_SERVICES, self::FIXTURE_PER_ENCODING)[0];
    }

    /**
     * The classes of the services registered in extension.neon.
     *
     * @return list<string>
     */
    private static function services(): array
    {
        preg_match_all('/^\s*(?:-|class:)\s+(PhpstanContracts\\\\[\w\\\\]+)\s*$/m', (string) file_get_contents(dirname(__DIR__, 3) . '/extension.neon'), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Each break of the discipline, as "<subject> <what>", where the subject is a property
     * ("<class>::$<name>"), a function ("<class>::<method>") or a class; and the classes whose state
     * can change.
     *
     * @param list<string> $codes
     * @param list<string> $services
     * @param list<string> $perEncoding
     * @return array{list<string>, list<string>}
     */
    private static function analyse(array $codes, array $services, array $perEncoding): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        /** @var list<Stmt\ClassLike> $classLikes */
        $classLikes = [];
        /** @var array<string, Stmt\ClassLike> $classes */
        $classes = [];
        /** @var array<string, list<array{int, bool}>> $byRef lower-case method => [position, variadic] of its by-reference parameters */
        $byRef = [];
        foreach ($codes as $code) {
            $statements = (new NodeTraverser(new NameResolver()))->traverse($parser->parse($code) ?? []);
            foreach (self::find($statements, static fn (Node $node): bool => $node instanceof Stmt\ClassLike, true) as $classLike) {
                assert($classLike instanceof Stmt\ClassLike);
                $classLikes[] = $classLike;
                if ($classLike->namespacedName !== null) {
                    $classes[$classLike->namespacedName->toString()] = $classLike;
                }
                foreach ($classLike->getMethods() as $method) {
                    foreach ($method->params as $position => $param) {
                        if ($param->byRef) {
                            $byRef[$method->name->toLowerString()][] = [$position, $param->variadic];
                        }
                    }
                }
            }
        }

        $hits = [];
        $longLived = [];
        $pending = array_values(array_filter($services, static fn (string $service): bool => isset($classes[$service])));
        while (($name = array_shift($pending)) !== null) {
            if (isset($longLived[$name])) {
                continue;
            }
            $longLived[$name] = true;
            foreach (self::properties($classes[$name]) as [$property, $type]) {
                foreach (self::typeNames($type) as $typeName) {
                    if (in_array($typeName, $perEncoding, true)) {
                        $hits[] = sprintf('%s::$%s holds a %s, which is made for one encoding', $name, $property, $typeName);
                    } elseif (isset($classes[$typeName])) {
                        $pending[] = $typeName;
                    }
                }
            }
        }

        $mutable = [];
        foreach ($classes as $name => $class) {
            $written = self::writtenOutsideConstructor($class, $byRef);
            $changing = [];
            foreach (self::properties($class) as [$property, $type, $readonly, $public]) {
                if ($readonly) {
                    continue;
                }
                if (isset($written[$property])) {
                    $changing[$property] = sprintf('%s::$%s is written outside the constructor', $name, $property);
                } elseif ($public) {
                    $changing[$property] = sprintf('%s::$%s can be written from outside the class', $name, $property);
                }
            }
            if ($changing !== []) {
                $mutable[] = $name;
            }
            if (isset($longLived[$name])) {
                $hits = [...$hits, ...array_values($changing)];
                foreach (self::properties($class) as [$property, $type]) {
                    $problem = self::mutableType($type);
                    if ($problem !== null) {
                        $hits[] = sprintf('%s::$%s %s', $name, $property, $problem);
                    }
                }
            } elseif ($changing !== [] && !in_array($name, $perEncoding, true)) {
                $hits[] = sprintf('%s has state that can change, and is neither a service nor in PER_ENCODING', $name);
            }
        }

        foreach ($classLikes as $class) {
            $className = $class->namespacedName?->toString();
            foreach ($class->getMethods() as $method) {
                $where = ($className ?? 'class@anonymous') . '::' . $method->name->toString();
                $nodes = self::find($method->stmts ?? [], static fn (): bool => true);
                $hits = [...$hits, ...self::functionHits($where, $className, $class, $method, $nodes, $classes, $byRef)];
            }
        }

        return [array_values(array_unique($hits)), $mutable];
    }

    /**
     * @param list<Node> $nodes the nodes of the function, without those of the classes it declares
     * @param array<string, Stmt\ClassLike> $classes
     * @param array<string, list<array{int, bool}>> $byRef
     * @return list<string>
     */
    private static function functionHits(string $where, ?string $className, Stmt\ClassLike $class, Stmt\ClassMethod $method, array $nodes, array $classes, array $byRef): array
    {
        $hits = [];
        $function = ['nodes' => $nodes, 'params' => self::parameterNames($method, $nodes), 'class' => $class];
        foreach ($nodes as $node) {
            foreach (self::writeTargets($node, $byRef) as $target) {
                $static = self::staticRoot($target, $className);
                if ($static !== null) {
                    $hits[] = sprintf('%s is a static property written in %s', $static, $where);
                }
            }
            if ($node instanceof Stmt\Static_) {
                $hits[] = sprintf('%s declares a static variable', $where);
            }
            if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier
                && in_array($node->name->toLowerString(), ['setattribute', 'setattributes'], true)
                && !self::isFresh($node->var, $function)) {
                $hits[] = sprintf('%s writes an attribute of a node it did not create', $where);
            }
            if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'traverse'
                && !self::isSafeTraversal($node, $function, $classes, $byRef)) {
                $hits[] = sprintf('%s traverses a tree it did not create with a visitor that can change it', $where);
            }
            if ($node instanceof Stmt\TryCatch) {
                $broad = self::unguardedBroadCatch($node);
                if ($broad !== null) {
                    $hits[] = sprintf('%s catches %s without rethrowing InvariantViolation first', $where, $broad);
                }
            }
        }

        return $hits;
    }

    /**
     * The non-static properties of a class-like: name, type, whether it is readonly, whether it is not private.
     *
     * @return list<array{string, Node|null, bool, bool}>
     */
    private static function properties(Stmt\ClassLike $class): array
    {
        $readonlyClass = $class instanceof Stmt\Class_ && $class->isReadonly();
        $properties = [];
        foreach ($class->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            foreach ($property->props as $item) {
                $properties[] = [$item->name->toString(), $property->type, $readonlyClass || $property->isReadonly(), !$property->isPrivate()];
            }
        }
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted() && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $properties[] = [$param->var->name, $param->type, $readonlyClass || $param->isReadonly(), !$param->isPrivate()];
            }
        }

        return $properties;
    }

    /**
     * The properties of the class written by its own methods, other than the constructor.
     *
     * @param array<string, list<array{int, bool}>> $byRef
     * @return array<string, true>
     */
    private static function writtenOutsideConstructor(Stmt\ClassLike $class, array $byRef): array
    {
        $written = [];
        foreach ($class->getMethods() as $method) {
            if ($method->name->toLowerString() === '__construct') {
                continue;
            }
            foreach (self::find($method->stmts ?? [], static fn (): bool => true) as $node) {
                foreach (self::writeTargets($node, $byRef) as $target) {
                    $property = self::ownRoot($target);
                    if ($property !== null) {
                        $written[$property] = true;
                    }
                }
            }
        }

        return $written;
    }

    private static function mutableType(?Node $type): ?string
    {
        if ($type === null) {
            return 'has no type, so it can hold an object whose contents can change';
        }
        if ($type instanceof Node\Identifier && in_array($type->toLowerString(), ['mixed', 'object'], true)) {
            return sprintf('has the type %s, so it can hold an object whose contents can change', $type->toLowerString());
        }
        foreach (self::typeNames($type) as $name) {
            foreach (self::MUTABLE_CONTAINERS as $container) {
                if (strcasecmp($name, $container) === 0 || is_a($name, $container, true)) {
                    return sprintf('has the type %s, whose contents can change', $name);
                }
            }
        }
        if ($type instanceof Node\NullableType || $type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type instanceof Node\NullableType ? [$type->type] : $type->types as $inner) {
                if ($inner instanceof Node\Identifier && in_array($inner->toLowerString(), ['mixed', 'object'], true)) {
                    return sprintf('has the type %s, so it can hold an object whose contents can change', $inner->toLowerString());
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function typeNames(?Node $type): array
    {
        return match (true) {
            $type instanceof Name => [$type->toString()],
            $type instanceof Node\NullableType => self::typeNames($type->type),
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_merge(...array_map(self::typeNames(...), $type->types)),
            default => [],
        };
    }

    /**
     * The expressions this node writes to.
     *
     * @param array<string, list<array{int, bool}>> $byRef
     * @return list<Expr>
     */
    private static function writeTargets(Node $node, array $byRef): array
    {
        if ($node instanceof Expr\AssignRef) {
            return [...self::destructured($node->var), $node->expr];
        }
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            return self::destructured($node->var);
        }
        if ($node instanceof Expr\PreInc || $node instanceof Expr\PostInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
            return [$node->var];
        }
        if ($node instanceof Stmt\Unset_) {
            return array_values($node->vars);
        }
        if ($node instanceof Stmt\Foreach_) {
            return [...($node->keyVar === null ? [] : [$node->keyVar]), ...self::destructured($node->valueVar), ...($node->byRef ? [$node->expr] : [])];
        }
        $positions = null;
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name && function_exists($node->name->toString())) {
            $positions = [];
            foreach ((new ReflectionFunction($node->name->toString()))->getParameters() as $parameter) {
                if ($parameter->isPassedByReference()) {
                    $positions[] = [$parameter->getPosition(), $parameter->isVariadic()];
                }
            }
        } elseif (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier) {
            $positions = $byRef[$node->name->toLowerString()] ?? [];
        }
        if ($positions === null || $positions === []) {
            return [];
        }
        $targets = [];
        foreach ($node->getArgs() as $index => $arg) {
            foreach ($positions as [$position, $variadic]) {
                if ($index === $position || ($variadic && $index > $position)) {
                    $targets[] = $arg->value;
                }
            }
        }

        return $targets;
    }

    /**
     * @return list<Expr>
     */
    private static function destructured(Expr $target): array
    {
        if (!$target instanceof Expr\List_ && !$target instanceof Expr\Array_) {
            return [$target];
        }
        $targets = [];
        foreach ($target->items as $item) {
            if ($item !== null) {
                $targets = [...$targets, ...self::destructured($item->value)];
            }
        }

        return $targets;
    }

    /**
     * The property of $this that a write to this expression changes, directly or inside it.
     */
    private static function ownRoot(Expr $target): ?string
    {
        while (true) {
            if ($target instanceof Expr\ArrayDimFetch) {
                $target = $target->var;
            } elseif ($target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch) {
                if ($target->var instanceof Expr\Variable && $target->var->name === 'this') {
                    return $target->name instanceof Node\Identifier ? $target->name->toString() : '{dynamic}';
                }
                $target = $target->var;
            } else {
                return null;
            }
        }
    }

    /**
     * The static property, "<class>::$<name>", that a write to this expression changes.
     */
    private static function staticRoot(Expr $target, ?string $className): ?string
    {
        while (true) {
            if ($target instanceof Expr\ArrayDimFetch || $target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch) {
                $target = $target->var;
            } elseif ($target instanceof Expr\StaticPropertyFetch) {
                $class = $target->class instanceof Name && !$target->class->isSpecialClassName() ? $target->class->toString() : ($className ?? 'class@anonymous');

                return sprintf('%s::$%s', $class, $target->name instanceof Node\VarLikeIdentifier ? $target->name->toString() : '{dynamic}');
            } else {
                return null;
            }
        }
    }

    /**
     * Whether a write to this expression changes a property of an object other than $this.
     */
    private static function writesForeignProperty(Expr $target): bool
    {
        while (true) {
            if ($target instanceof Expr\ArrayDimFetch) {
                $target = $target->var;
            } elseif ($target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch) {
                return !($target->var instanceof Expr\Variable && $target->var->name === 'this');
            } else {
                return false;
            }
        }
    }

    /**
     * @param list<Node> $nodes
     * @return array<string, true>
     */
    private static function parameterNames(Stmt\ClassMethod $method, array $nodes): array
    {
        $names = [];
        $functions = [$method, ...array_filter($nodes, static fn (Node $node): bool => $node instanceof Node\FunctionLike)];
        foreach ($functions as $function) {
            foreach ($function->getParams() as $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $names[$param->var->name] = true;
                }
            }
        }

        return $names;
    }

    /**
     * Whether the expression is a node the function creates: a `new`, or a variable that only such
     * expressions are assigned to.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     * @param array<string, true> $visiting the variables whose assignments are being read
     */
    private static function isFresh(Expr $expr, array $function, array $visiting = []): bool
    {
        if ($expr instanceof Expr\Variable) {
            if (!is_string($expr->name) || isset($visiting[$expr->name])) {
                return false;
            }
            $visiting[$expr->name] = true;

            return self::assignedOnly($expr, $function, static fn (Expr $value): bool => self::isFresh($value, $function, $visiting));
        }

        return match (true) {
            // null is no node, so a variable that holds it before a node is created holds no shared node either.
            $expr instanceof Expr\New_, $expr instanceof Expr\ConstFetch && $expr->name->toLowerString() === 'null' => true,
            $expr instanceof Expr\Ternary => $expr->if !== null && self::isFresh($expr->if, $function, $visiting) && self::isFresh($expr->else, $function, $visiting),
            $expr instanceof Expr\Match_ => $expr->arms !== [] && array_reduce($expr->arms, static fn (bool $all, Node\MatchArm $arm): bool => $all && self::isFresh($arm->body, $function, $visiting), true),
            default => false,
        };
    }

    /**
     * Whether a variable of the function, not a parameter, is assigned at least once, only by plain
     * assignments, and only values that pass the test.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     * @param callable(Expr): bool $test
     */
    private static function assignedOnly(Expr\Variable $variable, array $function, callable $test): bool
    {
        if (!is_string($variable->name) || isset($function['params'][$variable->name])) {
            return false;
        }
        $values = [];
        foreach ($function['nodes'] as $node) {
            $isAssign = $node instanceof Expr\Assign && $node->var instanceof Expr\Variable && $node->var->name === $variable->name;
            if ($isAssign) {
                $values[] = $node->expr;
                continue;
            }
            foreach (self::writeTargets($node, []) as $target) {
                if ($target instanceof Expr\Variable && $target->name === $variable->name) {
                    return false;
                }
            }
        }
        if ($values === []) {
            return false;
        }
        foreach ($values as $value) {
            if (!$test($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A traversal is safe when no visitor can change the tree, or when the tree is one the function
     * has just made: parsed, or cloned.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     * @param array<string, Stmt\ClassLike> $classes
     * @param array<string, list<array{int, bool}>> $byRef
     */
    private static function isSafeTraversal(Expr\MethodCall $traversal, array $function, array $classes, array $byRef): bool
    {
        $visitors = self::visitors($traversal->var, $function);
        if ($visitors !== null && array_reduce($visitors, static fn (bool $all, Expr $visitor): bool => $all && self::visitorKind($visitor, $function, $classes, $byRef) !== 'changing', true)) {
            return true;
        }
        $tree = $traversal->getArgs()[0]->value ?? null;

        return $tree !== null && self::isFreshTree($tree, $function, $classes, $byRef, []);
    }

    /**
     * The visitors of a traverser created in the function, or null when they cannot be read.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     * @return list<Expr>|null
     */
    private static function visitors(Expr $traverser, array $function): ?array
    {
        $isTraverser = static fn (Expr $expr): bool => $expr instanceof Expr\New_ && $expr->class instanceof Name && $expr->class->toString() === NodeTraverser::class;
        if ($isTraverser($traverser)) {
            assert($traverser instanceof Expr\New_);

            return array_values(array_map(static fn (Node\Arg $arg): Expr => $arg->value, $traverser->getArgs()));
        }
        if (!$traverser instanceof Expr\Variable || !self::assignedOnly($traverser, $function, $isTraverser)) {
            return null;
        }
        $visitors = [];
        foreach ($function['nodes'] as $node) {
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && $node->var->name === $traverser->name && $node->expr instanceof Expr\New_) {
                $visitors = [...$visitors, ...array_map(static fn (Node\Arg $arg): Expr => $arg->value, $node->expr->getArgs())];
            }
            if ($node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->var->name === $traverser->name
                && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'addvisitor') {
                $visitors = [...$visitors, ...array_map(static fn (Node\Arg $arg): Expr => $arg->value, $node->getArgs())];
            }
        }

        return array_values($visitors);
    }

    /**
     * 'cloning' for php-parser's CloningVisitor, 'reading' for a visitor that neither returns a
     * replacement nor writes to a node it visits, 'changing' for any other.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     * @param array<string, Stmt\ClassLike> $classes
     * @param array<string, list<array{int, bool}>> $byRef
     */
    private static function visitorKind(Expr $visitor, array $function, array $classes, array $byRef): string
    {
        if ($visitor instanceof Expr\Variable && is_string($visitor->name) && !isset($function['params'][$visitor->name])) {
            $kinds = [];
            foreach ($function['nodes'] as $node) {
                if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && $node->var->name === $visitor->name) {
                    $kinds[] = $node->expr instanceof Expr\New_ ? self::visitorKind($node->expr, $function, $classes, $byRef) : 'changing';
                }
            }

            return $kinds !== [] && !in_array('changing', $kinds, true) ? 'reading' : 'changing';
        }
        if (!$visitor instanceof Expr\New_) {
            return 'changing';
        }
        if ($visitor->class instanceof Name && $visitor->class->toString() === NodeVisitor\CloningVisitor::class) {
            return 'cloning';
        }
        $declaration = match (true) {
            $visitor->class instanceof Stmt\Class_ => $visitor->class,
            $visitor->class instanceof Name => $classes[$visitor->class->toString()] ?? null,
            default => null,
        };

        return $declaration !== null && self::isReadingVisitor($declaration, $byRef) ? 'reading' : 'changing';
    }

    /**
     * @param array<string, list<array{int, bool}>> $byRef
     */
    private static function isReadingVisitor(Stmt\ClassLike $visitor, array $byRef): bool
    {
        foreach ($visitor->getMethods() as $method) {
            $nodes = self::find($method->stmts ?? [], static fn (): bool => true);
            foreach ($nodes as $node) {
                if ($node instanceof Stmt\Return_ && in_array($method->name->toLowerString(), self::VISITOR_METHODS, true) && !self::returnsNoReplacement($node->expr)) {
                    return false;
                }
                if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), ['setattribute', 'setattributes'], true)) {
                    return false;
                }
                foreach (self::writeTargets($node, $byRef) as $target) {
                    if (self::writesForeignProperty($target)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private static function returnsNoReplacement(?Expr $returned): bool
    {
        return $returned === null
            || ($returned instanceof Expr\ConstFetch && $returned->name->toLowerString() === 'null')
            || ($returned instanceof Expr\ClassConstFetch && $returned->class instanceof Name
                && in_array($returned->class->toString(), [NodeVisitor::class, NodeTraverser::class], true)
                && $returned->name instanceof Node\Identifier && in_array($returned->name->toString(), self::VISIT_CONSTANTS, true));
    }

    /**
     * Whether the tree is one the function has just made: the result of a parser call, of a traversal
     * with php-parser's CloningVisitor, or of a traversal of such a tree.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     * @param array<string, Stmt\ClassLike> $classes
     * @param array<string, list<array{int, bool}>> $byRef
     * @param array<string, true> $visiting the variables whose assignments are being read
     */
    private static function isFreshTree(Expr $tree, array $function, array $classes, array $byRef, array $visiting): bool
    {
        if ($tree instanceof Expr\BinaryOp\Coalesce) {
            return self::isFreshTree($tree->left, $function, $classes, $byRef, $visiting)
                && (($tree->right instanceof Expr\Array_ && $tree->right->items === []) || self::isFreshTree($tree->right, $function, $classes, $byRef, $visiting));
        }
        if ($tree instanceof Expr\MethodCall && $tree->name instanceof Node\Identifier && $tree->name->toLowerString() === 'parse') {
            return self::isParser($tree->var, $function);
        }
        if ($tree instanceof Expr\MethodCall && $tree->name instanceof Node\Identifier && $tree->name->toLowerString() === 'traverse') {
            $visitors = self::visitors($tree->var, $function);
            if ($visitors !== null && $visitors !== [] && array_reduce($visitors, static fn (bool $all, Expr $visitor): bool => $all && self::visitorKind($visitor, $function, $classes, $byRef) === 'cloning', true)) {
                return true;
            }
            $inner = $tree->getArgs()[0]->value ?? null;

            return $inner !== null && self::isFreshTree($inner, $function, $classes, $byRef, $visiting);
        }
        if ($tree instanceof Expr\Variable && is_string($tree->name)) {
            if (isset($visiting[$tree->name])) {
                return true;
            }
            $visiting[$tree->name] = true;

            return self::assignedOnly($tree, $function, static fn (Expr $value): bool => self::isFreshTree($value, $function, $classes, $byRef, $visiting));
        }

        return false;
    }

    /**
     * A php-parser parser: a property of the class declared as one, or one a ParserFactory creates in place.
     *
     * @param array{nodes: list<Node>, params: array<string, true>, class: Stmt\ClassLike} $function
     */
    private static function isParser(Expr $receiver, array $function): bool
    {
        if ($receiver instanceof Expr\MethodCall) {
            return $receiver->var instanceof Expr\New_ && $receiver->var->class instanceof Name && $receiver->var->class->toString() === ParserFactory::class;
        }
        if ($receiver instanceof Expr\PropertyFetch && $receiver->var instanceof Expr\Variable && $receiver->var->name === 'this' && $receiver->name instanceof Node\Identifier) {
            foreach (self::properties($function['class']) as [$property, $type]) {
                if ($property === $receiver->name->toString() && self::typeNames($type) === [\PhpParser\Parser::class]) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The broad type caught before any clause that only rethrows an InvariantViolation, or null.
     */
    private static function unguardedBroadCatch(Stmt\TryCatch $try): ?string
    {
        foreach ($try->catches as $catch) {
            $types = array_map(static fn (Name $type): string => $type->toString(), $catch->types);
            if (in_array(self::INVARIANT_VIOLATION, $types, true) && self::onlyRethrows($catch)) {
                return null;
            }
            foreach ($types as $type) {
                if (in_array(strtolower($type), self::BROAD_CATCHES, true)) {
                    return $type;
                }
            }
        }

        return null;
    }

    private static function onlyRethrows(Stmt\Catch_ $catch): bool
    {
        $only = $catch->stmts[0] ?? null;

        return count($catch->stmts) === 1 && $catch->var !== null
            && $only instanceof Stmt\Expression && $only->expr instanceof Expr\Throw_
            && $only->expr->expr instanceof Expr\Variable && $only->expr->expr->name === $catch->var->name;
    }

    /**
     * The nodes under $nodes that pass the test, without entering a class-like unless asked to.
     *
     * @param array<Node> $nodes
     * @param callable(Node): bool $test
     * @return list<Node>
     */
    private static function find(array $nodes, callable $test, bool $intoClasses = false): array
    {
        $finder = new class ($test(...), $intoClasses) extends NodeVisitorAbstract {
            /** @var list<Node> */
            public array $found = [];

            /**
             * @param \Closure(Node): bool $test
             */
            public function __construct(private readonly \Closure $test, private readonly bool $intoClasses)
            {
            }

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Stmt\ClassLike && !$this->intoClasses) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                if (($this->test)($node)) {
                    $this->found[] = $node;
                }

                return null;
            }
        };
        (new NodeTraverser($finder))->traverse($nodes);

        return $finder->found;
    }
}

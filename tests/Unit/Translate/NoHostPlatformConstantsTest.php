<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\PlatformConstants;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The translation never reads what the PHP that runs the analysis says about its platform, its build or its
 * version: a constant modelled per platform has the value of the platform being proven (PlatformConstants),
 * and the others are refused. A read of the host would make the verdict depend on the analysing machine.
 * The test matches nodes, never text, so a name inside a message or a table is not a read.
 */
final class NoHostPlatformConstantsTest extends TestCase
{
    private const DIRECTORIES = ['Translate', 'Smt', 'Contract', 'Report', 'Rule'];

    /** Functions that read constants or facts of the running PHP. */
    private const FUNCTIONS = ['constant', 'defined', 'get_defined_constants', 'php_uname', 'phpversion'];

    /** The places that keep such a read, with why it cannot change a verdict. */
    private const ALLOWED = [
        'PhpstanContracts\Translate\Lookups::recordFile' => 'the letter case of a path on the analysing machine, which names its files for the result cache, not a value of the analysed code',
        'PhpstanContracts\Translate\Dependencies::filesOtherThan' => 'the letter case of a path on the analysing machine, which names its files for the result cache, not a value of the analysed code',
        'PhpstanContracts\Translate\LoadedFiles::key' => 'the letter case of a path on the analysing machine, which names its files, not a value of the analysed code',
        'PhpstanContracts\Translate\FileCheck::builtinConstant' => 'check 12 names the constants PHP already defines, for a refusal that never becomes a proof; the analysing PHP is assumed to load the extensions of production, as PHPStan\'s own reflection does',
    ];

    public function testTheTranslationReadsNoConstantOfTheHostThatDependsOnItsPlatformOrBuild(): void
    {
        $hits = [];
        foreach (self::DIRECTORIES as $directory) {
            $root = dirname(__DIR__, 3) . '/src/' . $directory;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $hits = [...$hits, ...self::hits((string) file_get_contents($file->getPathname()))];
                }
            }
        }
        $unexpected = array_values(array_filter($hits, static fn (string $hit): bool => !isset(self::ALLOWED[strtok($hit, ' ')])));
        self::assertSame([], $unexpected, 'Read the value of the platform being proven through Lookups::platformConstant(), or refuse the constant.');

        $used = array_map(static fn (string $hit): string => (string) strtok($hit, ' '), $hits);
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), $used)), 'An entry of the allow-list no longer has a hit: remove it.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenForms(): iterable
    {
        yield 'a modelled constant' => ['return PHP_EOL;', 'PHP_EOL'];
        yield 'a modelled constant, fully qualified' => ['return \DIRECTORY_SEPARATOR;', 'DIRECTORY_SEPARATOR'];
        yield 'a modelled constant, imported' => ['return SEP;', 'PATH_SEPARATOR'];
        yield 'a constant of the system PHP was compiled on' => ['return PHP_OS;', 'PHP_OS'];
        yield 'a constant of the version' => ['return PHP_VERSION_ID;', 'PHP_VERSION_ID'];
        yield 'a constant of a Windows build' => ['return PHP_WINDOWS_VERSION_MAJOR;', 'PHP_WINDOWS_VERSION_MAJOR'];
        yield 'constant()' => ["return constant('PHP_EOL');", 'constant()'];
        yield 'defined(), fully qualified and in another case' => ["return \\DEFINED('PHP_EOL');", 'defined()'];
        yield 'get_defined_constants()' => ['return get_defined_constants(true);', 'get_defined_constants()'];
        yield 'php_uname()' => ["return php_uname('s');", 'php_uname()'];
        yield 'phpversion()' => ['return phpversion();', 'phpversion()'];
        yield "PHPStan's value of a constant on this PHP" => ['return $name->getValueType();', '->getValueType()'];
        yield "PHPStan's value of a constant on this PHP, nullsafe" => ['return $name?->getValueType();', '->getValueType()'];
    }

    #[DataProvider('forbiddenForms')]
    public function testEachFormIsFound(string $body, string $form): void
    {
        self::assertSame(['Host\Reader::read ' . $form], self::hits(self::reader($body)));
    }

    public function testNamesInStringsAndOtherConstantsPass(): void
    {
        $code = self::reader(implode("\n", [
            "\$a = 'PHP_EOL' . \\PhpstanContracts\\Translate\\PlatformConstants::valueOn('PHP_OS_FAMILY', \$platform);",
            '$b = [PHP_INT_SIZE, PHP_INT_MAX, PHP_FLOAT_DIG, PHP_FLOAT_EPSILON, M_PI];',
            '$c = \Nope\PHP_EOL . Sub\PHP_OS;',
            '$d = \PhpstanContracts\Translate\CompiledFile::constant($classLike, $name);',
            'return $this->constant($name);',
        ]));

        self::assertSame([], self::hits($code));
    }

    private static function reader(string $body): string
    {
        return "<?php\nnamespace Host;\nuse const PATH_SEPARATOR as SEP;\nfinal class Reader\n{\n    public function read(mixed \$name, mixed \$platform, mixed \$classLike): mixed\n    {\n        {$body}\n    }\n}\n";
    }

    /**
     * Each read of the host in the code, as "<class>::<method> <what>".
     *
     * @return list<string>
     */
    private static function hits(string $code): array
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);
        $visitor = new class extends NodeVisitorAbstract {
            /** @var list<string> */
            public array $hits = [];

            /** @var list<string> */
            private array $where = [];

            public function enterNode(Node $node): null
            {
                if ($node instanceof Stmt\ClassLike) {
                    $this->where[] = $node->namespacedName?->toString() ?? 'class@anonymous';
                } elseif ($node instanceof Stmt\ClassMethod) {
                    $this->where[] = ($this->where[count($this->where) - 1] ?? '') . '::' . $node->name->toString();
                }
                $read = NoHostPlatformConstantsTest::read($node);
                if ($read !== null) {
                    $this->hits[] = ($this->where[count($this->where) - 1] ?? '(file)') . ' ' . $read;
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof Stmt\ClassLike || $node instanceof Stmt\ClassMethod) {
                    array_pop($this->where);
                }

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($statements);

        return $visitor->hits;
    }

    /**
     * What the node reads of the running PHP, or null.
     */
    public static function read(Node $node): ?string
    {
        if ($node instanceof Expr\ConstFetch) {
            $global = self::globalName($node->name);
            $modelled = $global !== null && (PlatformConstants::isModelled($global) || PlatformConstants::family($global) !== null);

            return $modelled ? $global : null;
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
            $global = self::globalName($node->name);

            return $global !== null && in_array(strtolower($global), self::FUNCTIONS, true) ? strtolower($global) . '()' : null;
        }
        if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Node\Identifier
            && $node->name->toLowerString() === 'getvaluetype') {
            return '->getValueType()';
        }

        return null;
    }

    /**
     * The global name PHP reads for a resolved name: a fully qualified name of one segment, or an
     * unqualified name, which falls back to the global constant or function.
     */
    private static function globalName(Name $name): ?string
    {
        if (count($name->getParts()) !== 1 || $name instanceof Name\Relative) {
            return null;
        }

        return $name->getFirst();
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\GlobalNames;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The structural half of the name rule: outside {@see GlobalNames}, no code of the translation tests the
 * form of a name (fully qualified, relative, its segments), or compares a name's text with true, false or
 * null. A reader that grows its own rule drifts from PHP's, as the relative names of contract strings did.
 * The test matches syntax, so it is a tripwire, not a proof: GlobalNamesTest and the rule tests check
 * the answers.
 */
final class NameRuleCensusTest extends TestCase
{
    private const DIRECTORIES = ['Translate', 'Contract', 'Rule', 'Report', 'Smt'];

    private const NAME_METHODS = ['isfullyqualified', 'isqualified', 'isunqualified', 'isrelative', 'isspecialclassname', 'getfirst', 'getlast', 'getparts'];

    private const NAME_CLASSES = [Name\FullyQualified::class, Name\Relative::class];

    private const KEYWORDS = ['true', 'false', 'null'];

    /** The places that keep a test of their own, with why it cannot read a name otherwise than PHP. */
    private const ALLOWED = [
        'PhpstanContracts\Translate\FileCheck::kinds' => 'isQualified() on a resolved tree, where it is true only for a name PHP reads in a namespace, and gives ANY, the conservative kind',
        'PhpstanContracts\Translate\FileCheck::typedValues' => "the default-value test compares toLowerString() of a resolved name with 'null', which a namespaced N\\null never equals",
        'PhpstanContracts\Translate\ValueKinds::of' => 'compares toLowerString() of a resolved name with the keywords, which a namespaced N\true never equals',
        'PhpstanContracts\Translate\Lookups::candidates' => "PHPStan's lookup order for the names its callers pass: fully qualified names they build, or names GlobalNames has decided",
    ];

    public function testNoCodeOutsideGlobalNamesTestsTheFormOfAName(): void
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

        $owner = GlobalNames::class . '::';
        $outside = array_values(array_filter($hits, static fn (string $hit): bool => !str_starts_with($hit, $owner)));
        $unexpected = array_values(array_filter($outside, static fn (string $hit): bool => !isset(self::ALLOWED[strtok($hit, ' ')])));
        self::assertSame([], $unexpected, 'Ask GlobalNames instead of testing the form of a name.');

        $used = array_map(static fn (string $hit): string => (string) strtok($hit, ' '), $outside);
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), $used)), 'An entry of the allow-list no longer has a hit: remove it.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenForms(): iterable
    {
        foreach (['isFullyQualified', 'isQualified', 'isUnqualified', 'isRelative', 'isSpecialClassName', 'getFirst', 'getLast', 'getParts'] as $method) {
            yield $method => [sprintf('return $name->%s();', $method), '->' . $method . '()'];
        }
        yield 'nullsafe getLast' => ['return $name?->getLast();', '->getLast()'];
        yield 'instanceof Name\FullyQualified' => ['return $name instanceof \PhpParser\Node\Name\FullyQualified;', 'instanceof PhpParser\Node\Name\FullyQualified'];
        yield 'instanceof an imported Name\Relative' => ['return $name instanceof Relative;', 'instanceof PhpParser\Node\Name\Relative'];
        yield '=== with toString()' => ["return strtolower(\$name->toString()) === 'true';", "=== 'true'"];
        yield '!== with toLowerString()' => ["return 'null' !== \$name->toLowerString();", "=== 'null'"];
        yield 'match arm' => ["return match (\$name->toLowerString()) { 'false' => 0, default => 1 };", "match arm 'false'"];
        yield 'in_array' => ["return in_array(ltrim(\$name->toLowerString(), '\\\\'), ['true', 'false'], true);", "in_array 'true'"];
    }

    #[DataProvider('forbiddenForms')]
    public function testEachFormIsFound(string $body, string $form): void
    {
        self::assertSame(['Census\Reader::read ' . $form], self::hits(self::reader($body)));
    }

    public function testTheFunctionsOfGlobalNamesPass(): void
    {
        $code = self::reader(implode("\n", [
            "if (\\PhpstanContracts\\Translate\\GlobalNames::keyword(\$name, \$namespace) === 'true') { return 1; }",
            "\$global = \\PhpstanContracts\\Translate\\GlobalNames::globalName(\$name, \$namespace);",
            "if (\$global !== null && in_array(strtolower(\$global), ['true', 'null'], true)) { return 2; }",
            "return match (\\PhpstanContracts\\Translate\\GlobalNames::keyword(\$name, \$namespace)) { 'false' => 3, default => \$name->toString() === 'PHP_EOL' ? 4 : 5 };",
        ]));

        self::assertSame([], self::hits($code));
    }

    private static function reader(string $body): string
    {
        return "<?php\nnamespace Census;\nuse PhpParser\\Node\\Name\\Relative;\nfinal class Reader\n{\n    public function read(\\PhpParser\\Node\\Name \$name, ?string \$namespace): mixed\n    {\n        {$body}\n    }\n}\n";
    }

    /**
     * Each test of the form of a name in the code, as "<class>::<method> <form>".
     *
     * @return list<string>
     */
    private static function hits(string $code): array
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);
        $census = new class extends NodeVisitorAbstract {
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
                foreach (NameRuleCensusTest::forms($node) as $form) {
                    $this->hits[] = ($this->where[count($this->where) - 1] ?? '(file)') . ' ' . $form;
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
        (new NodeTraverser($census))->traverse($statements);

        return $census->hits;
    }

    /**
     * The forms of the census that this node is.
     *
     * @return list<string>
     */
    public static function forms(Node $node): array
    {
        if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Node\Identifier
            && in_array($node->name->toLowerString(), self::NAME_METHODS, true)) {
            return ['->' . $node->name->toString() . '()'];
        }
        if ($node instanceof Expr\Instanceof_ && $node->class instanceof Name && in_array($node->class->toString(), self::NAME_CLASSES, true)) {
            return ['instanceof ' . $node->class->toString()];
        }
        if ($node instanceof Expr\BinaryOp\Identical || $node instanceof Expr\BinaryOp\NotIdentical) {
            $keyword = self::keyword($node->left) ?? self::keyword($node->right);
            $other = self::keyword($node->left) !== null ? $node->right : $node->left;

            return $keyword !== null && self::readsNameText($other) ? ["=== '" . $keyword . "'"] : [];
        }
        if ($node instanceof Expr\Match_ && self::readsNameText($node->cond)) {
            $forms = [];
            foreach ($node->arms as $arm) {
                foreach ($arm->conds ?? [] as $cond) {
                    $keyword = self::keyword($cond);
                    if ($keyword !== null) {
                        $forms[] = "match arm '" . $keyword . "'";
                    }
                }
            }

            return $forms;
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'in_array') {
            $subject = $node->args[0] ?? null;
            $haystack = $node->args[1] ?? null;
            if (!$subject instanceof Node\Arg || !$haystack instanceof Node\Arg || !$haystack->value instanceof Expr\Array_ || !self::readsNameText($subject->value)) {
                return [];
            }
            foreach ($haystack->value->items as $item) {
                $keyword = self::keyword($item->value);
                if ($keyword !== null) {
                    return ["in_array '" . $keyword . "'"];
                }
            }
        }

        return [];
    }

    private static function keyword(Node $node): ?string
    {
        return $node instanceof String_ && in_array(strtolower($node->value), self::KEYWORDS, true) ? strtolower($node->value) : null;
    }

    /**
     * Whether the expression contains a call of toString() or toLowerString(), the text of a name.
     */
    private static function readsNameText(Node $node): bool
    {
        return (new NodeFinder())->findFirst($node, static fn (Node $inner): bool => ($inner instanceof Expr\MethodCall || $inner instanceof Expr\NullsafeMethodCall)
            && $inner->name instanceof Node\Identifier && in_array($inner->name->toLowerString(), ['tostring', 'tolowerstring'], true)) !== null;
    }
}

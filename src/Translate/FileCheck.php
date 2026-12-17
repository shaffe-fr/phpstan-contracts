<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpstanContracts\Exception\InvariantViolation;
use PHPStan\Reflection\ClassReflection;
use Throwable;

/**
 * The files an access makes PHP compile and include, checked for everything constant values can do
 * there, whatever the load order and whether opcache is on (design section 1.7).
 *
 * The compile part (checks 5, 11, 3, 1, 2) covers what can stop PHP while it compiles a file: an invalid
 * `\u{` escape, an import of a reserved name or of a name the file declares, a constant expression PHP
 * rejects, an array literal PHP may fold with an array as a key or a spread of something else, and a
 * typed value that does not fit. The include part (checks 6, 12, 4, 9,
 * 8, 10, 7) covers what runs when PHP includes the file: top-level code, names PHP already has, global
 * constants, inherited constants, trait composition, class linking and declaration order. Each part is memoized per file and
 * contents, with what it read.
 */
final class FileCheck
{
    /** The built-in interfaces whose own checks the extension models (check 10, condition 6). */
    private const MODELLED_INTERFACES = ['countable', 'arrayaccess', 'stringable', 'jsonserializable', 'traversable', 'iterator', 'iteratoraggregate', 'throwable', 'unitenum', 'backedenum', 'datetimeinterface'];

    /** The names PHP forbids as the alias of an imported class (check 11) and as the name of a class-like (check 12). */
    private const RESERVED_CLASS_NAMES = ['self', 'parent', 'static', 'bool', 'false', 'float', 'int', 'null', 'string', 'true', 'void', 'never', 'iterable', 'object', 'mixed'];

    /** The extensions every PHP has: they cannot be disabled when PHP is built (check 12). */
    private const CORE_EXTENSIONS = ['Core', 'date', 'hash', 'json', 'pcre', 'random', 'Reflection', 'SPL', 'standard'];

    /** The magic methods PHP forbids in an enum. */
    private const ENUM_FORBIDDEN_MAGIC = ['__construct', '__destruct', '__clone', '__get', '__set', '__unset', '__isset', '__tostring', '__debuginfo', '__serialize', '__unserialize', '__sleep', '__wakeup', '__set_state'];

    /** @var array<string, array{string|null, ?ConstantRefusal, Dependencies}> */
    private array $compile = [];

    /** @var array<string, array{string|null, ?ConstantRefusal, list<string>, Dependencies}> path key => [contents, failure, needs] */
    private array $include = [];

    /** @var array<string, array{string|null, ?ConstantRefusal, array<string, string>, Dependencies}> global constants of a file: failure, touched */
    private array $globals = [];

    /** @var array<string, int> check => times run */
    public static array $coverage = [];

    /** @var array<string, array{string, bool}>|null the constants of the extensions of this process, by PHP's key (check 12) */
    private static ?array $builtinConstants = null;

    public function __construct(
        private readonly ConstantEvaluator $evaluator,
        private readonly Lookups $lookups,
    ) {
    }

    /**
     * Checks the files that loading these classes makes PHP compile and include, and the files their
     * declarations need in turn.
     *
     * @param list<string> $classes
     * @throws ConstantRefusal W2 around the first failure
     */
    public function closure(array $classes, LoadedFiles $loaded): void
    {
        $pending = $classes;
        $seenClasses = [];
        $seenFiles = [];
        while (($class = array_shift($pending)) !== null) {
            if (isset($seenClasses[strtolower($class)]) || !$this->lookups->hasClass($class)) {
                continue;
            }
            $seenClasses[strtolower($class)] = true;
            $reflection = $this->lookups->getClass($class);
            if ($reflection->isBuiltin() || $loaded->declared($reflection->getName())) {
                continue;
            }
            $path = $reflection->getFileName();
            $full = $path === null || !$loaded->compiled($path);
            $wrap = $full
                ? sprintf('PHP compiles the whole file that declares %s when it loads that class, and part of that file is refused: ', $reflection->getDisplayName())
                : sprintf('%s is not the verified class or one of its ancestors, so PHP may not have declared it while it included its file, and part of that file is refused: ', $reflection->getDisplayName());
            if ($path === null) {
                throw new ConstantRefusal(RefusalRule::FileUnreadable, $wrap . 'the extension cannot read that file: the class is not declared in a file. Declare the class in a file that PHPStan analyses.', overApproximated: true);
            }
            $file = $this->evaluator->file($path);
            if (is_string($file)) {
                throw new ConstantRefusal(RefusalRule::FileUnreadable, $wrap . sprintf('the extension cannot read that file: %s. Fix the file so that it can be read and parsed.', $file), overApproximated: true);
            }
            if (!$this->declaredAtTopLevel($file, $reflection->getName())) {
                $conditional = $this->topLevelCode($file);
                if ($conditional !== null) {
                    throw $conditional->wrap($wrap, true, true);
                }
                throw new ConstantRefusal(RefusalRule::DeclarationOrder, sprintf(
                    '%s is declared only inside a function of %s, so PHP has not declared it unless that function has run, and throws a "not found" Error. Declare %s at the top level of its file.',
                    $reflection->getDisplayName(),
                    $path,
                    $reflection->getDisplayName(),
                ), overApproximated: true);
            }
            $key = LoadedFiles::key($path);
            if (isset($seenFiles[$key]) && ($seenFiles[$key] || !$full)) {
                continue;
            }
            $seenFiles[$key] = $full;
            if ($full) {
                $failure = $this->compilePart($file);
                if ($failure !== null) {
                    throw $failure->wrap($wrap, true, true);
                }
            }
            [$failure, $needs] = $this->includePart($file);
            if ($failure !== null) {
                throw $failure->wrap($wrap, true, true);
            }
            foreach ($needs as $need) {
                $pending[] = $need;
            }
        }
    }

    private function declaredAtTopLevel(CompiledFile $file, string $class): bool
    {
        foreach ($file->declarations($class) as [, , $topLevel]) {
            if ($topLevel) {
                return true;
            }
        }

        return false;
    }

    // ----- Compile part: checks 5, 11, 3, 1, 2 -----

    public function compilePart(CompiledFile $file): ?ConstantRefusal
    {
        $key = LoadedFiles::key($file->path);
        $contents = sha1($file->code);
        if (isset($this->compile[$key]) && $this->compile[$key][0] === $contents) {
            $this->lookups->replay($this->compile[$key][2]);

            return $this->compile[$key][1];
        }
        [$failure, $dependencies] = $this->lookups->capture(fn (): ?ConstantRefusal => $this->escapes($file)
            ?? $this->imports($file)
            ?? $this->syntax($file)
            ?? $this->arrayFolds($file)
            ?? $this->typedValues($file));
        $this->compile[$key] = [$contents, $failure, $dependencies];

        return $failure;
    }

    /**
     * Check 5: a `\u{` escape without hex digits anywhere in the file is a parse error for the whole file.
     */
    private function escapes(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check5'] = (self::$coverage['check5'] ?? 0) + 1;
        // The host lexer warns about an octal escape over \377 while it reads it, as a compile warning that
        // no error handler receives; that is the file's diagnostic, which the loop below reports.
        try {
            $tokens = @token_get_all($file->code);
        } catch (InvariantViolation $violation) {
            throw $violation;
        } catch (Throwable $error) {
            return new ConstantRefusal(RefusalRule::FileUnreadable, sprintf('the extension cannot read that file: %s. Fix the file so that it can be read and parsed.', $error->getMessage()));
        }
        $nowdoc = false;
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            if ($id === T_START_HEREDOC) {
                $nowdoc = str_contains($text, "'");
                continue;
            }
            if ($id === T_END_HEREDOC) {
                $nowdoc = false;
                continue;
            }
            $escaped = ($id === T_CONSTANT_ENCAPSED_STRING && ($text[0] === '"' || str_starts_with(strtolower($text), 'b"')))
                || ($id === T_ENCAPSED_AND_WHITESPACE && !$nowdoc);
            if ($escaped && PhpValues::invalidEscape($text) !== null) {
                return InitializerInterpreter::invalidEscape(sprintf('The string on line %d', $line));
            }
            $octal = $escaped ? PhpValues::octalOverflow($text) : null;
            if ($octal !== null) {
                return new ConstantRefusal(RefusalRule::OctalEscapeOverflow, sprintf(
                    'The string on line %d holds the escape %s, which is over \377: PHP prints a warning when it compiles the file and keeps the low byte. Write \x%02x instead.',
                    $line,
                    $octal,
                    octdec(substr($octal, 1)) & 0xFF,
                ), true);
            }
        }

        return null;
    }

    /**
     * Check 11: PHP stops the whole file with a fatal error when a `use` import takes a reserved name, or a
     * name that the file also declares for a class-like, a function or a constant ("the name is already in
     * use"). An import and a declaration whose names differ only in case, or that are in different
     * namespace blocks, are refused too: the fatal error then depends on the order and the case of the
     * names, and the refusal says it is an over-approximation where PHP does not fail.
     */
    private function imports(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check11'] = (self::$coverage['check11'] ?? 0) + 1;
        $kinds = [Stmt\Use_::TYPE_NORMAL => 'class-like', Stmt\Use_::TYPE_FUNCTION => 'function', Stmt\Use_::TYPE_CONSTANT => 'constant'];
        // Every declaration of the file, nested ones included, as PHP compiles them: in source order.
        /** @var array<int, list<array{string, int, int, int}>> $declared kind => [name, position, namespace block, line] */
        $declared = [Stmt\Use_::TYPE_NORMAL => [], Stmt\Use_::TYPE_FUNCTION => [], Stmt\Use_::TYPE_CONSTANT => []];
        /** @var list<array{int, Stmt\Use_|Stmt\GroupUse, string|null}> $uses namespace block, statement, namespace */
        $uses = [];
        $blocks = [];
        foreach ($file->statements as $statement) {
            $blocks[] = $statement instanceof Stmt\Namespace_ ? [$statement->stmts, $statement->name?->toString()] : [[$statement], null];
        }
        foreach ($blocks as $block => [$statements, $namespace]) {
            foreach ($statements as $statement) {
                if ($statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse) {
                    $uses[] = [$block, $statement, $namespace];
                }
            }
            foreach ((new NodeFinder())->find($statements, static fn (Node $node): bool => $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_ || $node instanceof Stmt\Const_) as $node) {
                if ($node instanceof Stmt\Const_) {
                    foreach ($node->consts as $const) {
                        $declared[Stmt\Use_::TYPE_CONSTANT][] = [($const->namespacedName ?? $const->name)->toString(), $const->getStartFilePos(), $block, $const->getStartLine()];
                    }
                } elseif (($node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) && $node->namespacedName !== null) {
                    $declared[$node instanceof Stmt\Function_ ? Stmt\Use_::TYPE_FUNCTION : Stmt\Use_::TYPE_NORMAL][] = [$node->namespacedName->toString(), $node->getStartFilePos(), $block, $node->getStartLine()];
                }
            }
        }
        foreach ($uses as [$block, $use, $namespace]) {
            foreach ($use->uses as $item) {
                $kind = $use->type !== Stmt\Use_::TYPE_UNKNOWN ? $use->type : $item->type;
                $target = $use instanceof Stmt\GroupUse ? Node\Name::concat($use->prefix, $item->name)?->toString() ?? $item->name->toString() : $item->name->toString();
                $alias = $item->getAlias()->toString();
                if ($kind === Stmt\Use_::TYPE_NORMAL && in_array(strtolower($alias), self::RESERVED_CLASS_NAMES, true)) {
                    return new ConstantRefusal(RefusalRule::NameInUse, sprintf(
                        'The import of %s on line %d takes the name %s, which PHP reserves, so PHP stops the whole file with a fatal error. Import it under another name.',
                        $target,
                        $item->getStartLine(),
                        $alias,
                    ));
                }
                if ($kind === Stmt\Use_::TYPE_CONSTANT && in_array(strtolower($alias), ['true', 'false', 'null'], true)) {
                    // PHP 8.5 compiles it, and then reads the import where the file writes that name.
                    return new ConstantRefusal(RefusalRule::NameInUse, sprintf(
                        'The import of %s on line %d takes the name %s of a constant built into the language, which the extension does not model. Import it under another name.',
                        $target,
                        $item->getStartLine(),
                        $alias,
                    ), overApproximated: true);
                }
                if (!isset($kinds[$kind])) {
                    continue;
                }
                $qualified = $namespace === null ? $alias : $namespace . '\\' . $alias;
                $position = $item->getStartFilePos();
                foreach ($declared[$kind] as [$name, $at, $declaredIn, $line]) {
                    $same = $kind === Stmt\Use_::TYPE_CONSTANT ? $target === $name : strcasecmp($target, $name) === 0;
                    if ($same || strcasecmp($name, $qualified) !== 0) {
                        continue;
                    }
                    $fails = $kind === Stmt\Use_::TYPE_CONSTANT
                        // PHP looks a constant declared earlier up under the lower-case namespace and the alias as written.
                        ? ($at < $position && ($namespace === null ? $alias : strtolower($namespace) . '\\' . $alias) === $name && strcasecmp($target, $name) !== 0)
                            || ($position < $at && $declaredIn === $block && $qualified === $name)
                        : $at < $position || $declaredIn === $block;

                    return new ConstantRefusal(RefusalRule::NameInUse, sprintf(
                        'The import of %s on line %d as %s names the %s %s that the file declares on line %d, %s. Rename the import or the declaration.',
                        $target,
                        $item->getStartLine(),
                        $alias,
                        $kinds[$kind],
                        $name,
                        $line,
                        $fails
                            ? 'so PHP stops the whole file with a fatal error: the name is already in use'
                            : 'and PHP stops the whole file with a fatal error for some orders of the two and some cases of their letters, which the extension does not model',
                    ), overApproximated: !$fails);
                }
            }
        }

        return null;
    }

    /**
     * Check 3: what PHP does not accept in a constant expression stops the whole file. Whether `self` and
     * `parent` are valid depends on the class scope PHP compiles the expression in, which the walk tracks:
     * a class-like sets it, a function outside a class clears it, and a closure, an arrow function, a trait
     * and the top level of the file leave it to run time. The value of a declare directive is a constant
     * expression too, which PHP checks while it compiles the file.
     */
    private function syntax(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check3'] = (self::$coverage['check3'] ?? 0) + 1;
        // The statements that open the file, outside any namespace: the only place of strict_types.
        $opening = [];
        foreach ($file->statements as $statement) {
            if (!$statement instanceof Stmt\Declare_ && !$statement instanceof Stmt\Nop) {
                break;
            }
            $opening[spl_object_id($statement)] = true;
        }
        $failure = null;
        $visit = function (Node $node, CompileScope $scope, ?Stmt\ClassLike $classLike) use (&$visit, &$failure, $opening): void {
            if ($failure !== null) {
                return;
            }
            if ($node instanceof Stmt\Declare_) {
                $failure = self::declaration($node, isset($opening[spl_object_id($node)]));
                if ($failure !== null) {
                    return;
                }
            }
            if ($node instanceof Stmt\ClassLike) {
                $classLike = $node;
                $scope = CompileScope::of($node);
            } elseif ($node instanceof Stmt\Function_) {
                $scope = CompileScope::NoClass;
            } elseif ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                $scope = CompileScope::Unknown;
            }
            if ($node instanceof Node\Attribute) {
                $failure = InitializerInterpreter::unsupportedArguments($node->args, true, sprintf('The attribute %s on line %d', $node->name->toString(), $node->getStartLine()));
            }
            foreach ($this->constantExpressions($node, $classLike) as [$expr, $newAllowed, $subject]) {
                $failure ??= InitializerInterpreter::unsupportedNode($expr, $newAllowed, $subject, $scope);
            }
            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->$name;
                foreach (is_array($child) ? $child : [$child] as $part) {
                    if ($part instanceof Node) {
                        $visit($part, $scope, $classLike);
                    }
                }
            }
        };
        foreach ($file->topLevel as [$statement]) {
            $visit($statement, CompileScope::Unknown, null);
        }

        return $failure;
    }

    /**
     * A declare statement as PHP's compiler accepts it, and as the extension models it: only
     * `declare(strict_types=0)` or `declare(strict_types=1)` with a literal value, without a block, among
     * the statements that open the file. PHP stops the whole file on a strict_types elsewhere or with
     * another value, and checks the value of the other directives while it compiles, with a fatal error
     * or a warning.
     */
    private static function declaration(Stmt\Declare_ $declare, bool $opening): ?ConstantRefusal
    {
        $strict = count($declare->declares) === 1 && $declare->declares[0]->key->toLowerString() === 'strict_types';
        if (!$strict) {
            self::$coverage['declare-other'] = (self::$coverage['declare-other'] ?? 0) + 1;

            return new ConstantRefusal(RefusalRule::TopLevelCode, sprintf(
                'The declare statement on line %d sets a directive other than strict_types alone, whose value PHP checks while it compiles the file, with a fatal error or a warning, which the extension does not model. Remove the directive.',
                $declare->getStartLine(),
            ));
        }
        $value = $declare->declares[0]->value;
        if (!$opening || $declare->stmts !== null || !$value instanceof Node\Scalar\Int_ || ($value->value !== 0 && $value->value !== 1)) {
            self::$coverage['declare-strict-types'] = (self::$coverage['declare-strict-types'] ?? 0) + 1;

            return new ConstantRefusal(RefusalRule::TopLevelCode, sprintf(
                'The declare(strict_types) on line %d is not among the statements that open the file, outside any namespace, has a block, or has another value than the literal 0 or 1, so PHP stops the whole file when it compiles it. Write declare(strict_types=1); as the first statement of the file.',
                $declare->getStartLine(),
            ));
        }

        return null;
    }

    /**
     * The constant expressions a node holds directly: member initializers (C1), parameter defaults (C2),
     * attribute arguments (C3) and global constants (C5).
     *
     * @return list<array{Expr, bool, string}>
     */
    private function constantExpressions(Node $node, ?Stmt\ClassLike $classLike): array
    {
        $class = self::name($classLike);
        $found = [];
        if ($node instanceof Stmt\ClassConst) {
            foreach ($node->consts as $const) {
                $found[] = [$const->value, false, sprintf('The initializer of %s::%s', $class, $const->name->toString())];
            }
        } elseif ($node instanceof Stmt\EnumCase && $node->expr !== null) {
            $found[] = [$node->expr, false, sprintf('The value of case %s::%s', $class, $node->name->toString())];
        } elseif ($node instanceof Stmt\Property) {
            foreach ($node->props as $item) {
                if ($item->default !== null) {
                    $found[] = [$item->default, false, sprintf('The default value of %s::$%s', $class, $item->name->toString())];
                }
            }
        } elseif ($node instanceof Node\Param && $node->default !== null && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $found[] = [$node->default, true, sprintf('The default value of parameter $%s on line %d', $node->var->name, $node->getStartLine())];
        } elseif ($node instanceof Node\Attribute) {
            foreach ($node->args as $arg) {
                $found[] = [$arg->value, true, sprintf('The attribute argument on line %d', $arg->getStartLine())];
            }
        } elseif ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $const) {
                $found[] = [$const->value, true, sprintf('The initializer of constant %s', ($const->namespacedName ?? $const->name)->toString())];
            }
        }

        if ($found !== []) {
            $context = match (true) {
                $node instanceof Node\Param => 'C2',
                $node instanceof Node\Attribute => 'C3',
                $node instanceof Stmt\Const_ => 'C5',
                default => 'C1',
            };
            self::$coverage[$context] = (self::$coverage[$context] ?? 0) + 1;
        }

        return $found;
    }

    /**
     * Check 1: PHP folds an array literal while compiling when every item folds, and stops the whole file
     * on an array used as a key or a spread of something else than an array.
     */
    private function arrayFolds(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check1'] = (self::$coverage['check1'] ?? 0) + 1;
        $failure = null;
        $this->walk($file, function (Node $node, ?Stmt\ClassLike $classLike, ?string $namespace) use (&$failure): void {
            if ($failure !== null || !$node instanceof Expr\Array_) {
                return;
            }
            foreach ($node->items as $item) {
                if (($item->key !== null && !ValueKinds::mayFold($item->key)) || !ValueKinds::mayFold($item->value)) {
                    return;
                }
            }
            $subject = sprintf('The array literal on line %d', $node->getStartLine());
            $scope = $this->scopeFor($classLike, $namespace);
            foreach ($node->items as $item) {
                $position = $item->unpack ? $item->value : $item->key;
                if ($position === null) {
                    continue;
                }
                try {
                    $value = $this->evaluator->interpreter()->evaluate($position, $scope, $subject);
                } catch (ConstantRefusal $refusal) {
                    self::$coverage['rule:' . $refusal->rule->value] = (self::$coverage['rule:' . $refusal->rule->value] ?? 0) + 1;
                    $failure = match ($refusal->failure()) {
                        Failure::RunTime => null,
                        Failure::CompileTime => $refusal,
                        Failure::Conservative => $this->mayBreakFold($position, $item->unpack, $namespace)
                            ? $refusal->wrap($item->unpack
                                ? sprintf('%s spreads a value that the extension cannot evaluate, and PHP stops the whole file with a fatal error if it computes anything but an array there while compiling: ', $subject)
                                : sprintf('%s has an array key that the extension cannot evaluate, and PHP stops the whole file with a fatal error if it computes an array there while compiling: ', $subject), true)
                            : null,
                    };
                    if ($failure !== null) {
                        return;
                    }
                    continue;
                }
                if ($item->unpack && !is_array($value)) {
                    $failure = InitializerInterpreter::spreadOperand($subject, $value);

                    return;
                }
                if (!$item->unpack && is_array($value)) {
                    $failure = new ConstantRefusal(RefusalRule::IllegalKeyArray, sprintf('%s uses an array as an array key: PHP stops with "Illegal offset type", for the whole file when it computes the key while compiling. Use an int or a string key.', $subject));

                    return;
                }
            }
        });

        return $failure;
    }

    private function mayBreakFold(Expr $position, bool $spread, ?string $namespace): bool
    {
        $kinds = $this->kinds($position, $namespace);

        return $spread ? ($kinds & ~ValueKinds::ARRAY) !== 0 : ($kinds & (ValueKinds::ARRAY | ValueKinds::ANY)) !== 0;
    }

    /**
     * The kinds of value an expression of a file in that namespace can have whatever its operands are. The
     * kind of a built-in constant comes from {@see BuiltinConstantKinds}, never from the PHP that runs the
     * analysis, so that the verdict is the same on every machine.
     */
    public function kinds(Expr $expr, ?string $namespace): int
    {
        return ValueKinds::of(
            $expr,
            function (Expr\ConstFetch $fetch) use ($namespace): int {
                if ($fetch->name->isQualified()) {
                    return ValueKinds::ANY;
                }
                $name = ltrim($fetch->name->toString(), '\\');
                // PHP reads an unqualified name in the namespace first, and that constant can have any value.
                $candidate = GlobalNames::shadowCandidate($fetch->name, $namespace);
                if ($candidate !== null && $this->evaluator->hasNamespacedConstant($candidate)) {
                    return ValueKinds::ANY;
                }

                return BuiltinConstantKinds::ofGlobal($name);
            },
            function (Expr\ClassConstFetch $fetch): int {
                if (!$fetch->class instanceof Node\Name || !$fetch->name instanceof Node\Identifier || !$this->lookups->hasClass($fetch->class->toString())) {
                    return ValueKinds::ANY;
                }
                $class = $this->lookups->getClass($fetch->class->toString());

                return $class->isBuiltin() ? BuiltinConstantKinds::ofClassConstant($class->getName(), $fetch->name->toString()) : ValueKinds::ANY;
            },
        );
    }

    /**
     * Check 2: a typed constant, property or parameter default, or a case of a backed enum, that PHP can
     * compute while compiling and that does not fit its type stops the whole file.
     */
    private function typedValues(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check2'] = (self::$coverage['check2'] ?? 0) + 1;
        foreach ($file->classLikes as [$classLike, $namespace]) {
            $failure = $this->typedMembers($classLike, $namespace);
            if ($failure !== null) {
                return $failure;
            }
        }
        $failure = null;
        $this->walk($file, function (Node $node, ?Stmt\ClassLike $classLike, ?string $namespace) use (&$failure): void {
            if ($failure !== null || !$node instanceof Node\Param || $node->default === null || $node->type === null || !$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
                return;
            }
            $what = sprintf('Parameter $%s on line %d', $node->var->name, $node->getStartLine());
            $class = $classLike === null ? null : $this->resolvable($classLike);
            $literalNull = $node->default instanceof Expr\ConstFetch && $node->default->name->toLowerString() === 'null';
            $failure = $this->typedOutcome(
                fn (): mixed => DeclaredType::fromNode($node->type, $class?->getName(), $class?->getParentClass()?->getName())->fit(
                    $this->evaluator->interpreter()->evaluate($node->default, $this->scopeFor($classLike, $namespace), sprintf('The default value of parameter $%s on line %d', $node->var->name, $node->getStartLine())),
                    $this->evaluator->isA(...),
                    $literalNull,
                    $what,
                    true,
                ),
                DeclaredType::fromNode($node->type, null, null),
                $node->default,
                $namespace,
                $what,
            );
        });

        return $failure;
    }

    private function typedMembers(Stmt\ClassLike $classLike, ?string $namespace): ?ConstantRefusal
    {
        $class = $this->resolvable($classLike);
        $display = self::name($classLike);
        $trait = $classLike instanceof Stmt\Trait_;
        $scope = $this->scopeFor($classLike, $namespace);
        foreach ($classLike->stmts as $statement) {
            if ($statement instanceof Stmt\ClassConst && $statement->type !== null) {
                foreach ($statement->consts as $const) {
                    $name = $const->name->toString();
                    $what = sprintf('Constant %s::%s', $display, $name);
                    $type = $statement->type;
                    $failure = $this->typedOutcome(
                        fn (): mixed => $class !== null && !$trait
                            ? $this->evaluator->constantValue($class, $name)
                            : DeclaredType::fromNode($type, $class?->getName(), $class?->getParentClass()?->getName())->fit(
                                $this->evaluator->interpreter()->evaluate($const->value, $scope, sprintf('The initializer of %s::%s', $display, $name)),
                                $this->evaluator->isA(...),
                                false,
                                $what,
                            ),
                        DeclaredType::fromNode($type, null, null),
                        $const->value,
                        $namespace,
                        $what,
                    );
                    if ($failure !== null) {
                        return $failure;
                    }
                }
            }
            if ($statement instanceof Stmt\Property && $statement->type !== null) {
                foreach ($statement->props as $item) {
                    if ($item->default === null) {
                        continue;
                    }
                    $name = $item->name->toString();
                    $what = sprintf('Property %s::$%s', $display, $name);
                    $type = $statement->type;
                    $static = ($statement->flags & Modifiers::STATIC) !== 0;
                    $failure = $this->typedOutcome(
                        fn (): mixed => $class !== null && !$trait
                            ? $this->evaluator->propertyDefault($class, $classLike, $namespace, $name, $static)
                            : DeclaredType::fromNode($type, $class?->getName(), $class?->getParentClass()?->getName())->fit(
                                $this->evaluator->interpreter()->evaluate($item->default, $scope, sprintf('The default value of %s::$%s', $display, $name)),
                                $this->evaluator->isA(...),
                                false,
                                $what,
                            ),
                        DeclaredType::fromNode($type, null, null),
                        $item->default,
                        $namespace,
                        $what,
                    );
                    if ($failure !== null) {
                        return $failure;
                    }
                }
            }
        }
        if ($classLike instanceof Stmt\Enum_ && $classLike->scalarType !== null) {
            $backing = $classLike->scalarType->toLowerString();
            $seen = [];
            foreach ($classLike->stmts as $statement) {
                if (!$statement instanceof Stmt\EnumCase || $statement->expr === null) {
                    continue;
                }
                $case = $statement->name->toString();
                try {
                    $value = $class !== null
                        ? $this->evaluator->caseMember($class, $case)
                        : $this->evaluator->interpreter()->evaluate($statement->expr, $scope, sprintf('The value of case %s::%s', $display, $case));
                } catch (ConstantRefusal $refusal) {
                    self::$coverage['rule:' . $refusal->rule->value] = (self::$coverage['rule:' . $refusal->rule->value] ?? 0) + 1;
                    if ($refusal->failure() === Failure::RunTime) {
                        continue;
                    }
                    if ($refusal->failure() === Failure::CompileTime) {
                        return $refusal;
                    }
                    $kinds = $this->kinds($statement->expr, $namespace);
                    if (($kinds & ValueKinds::ANY) === 0 && $kinds === ($backing === 'int' ? ValueKinds::INT : ValueKinds::STRING)) {
                        continue;
                    }

                    return $refusal->wrap(sprintf('The value of case %s::%s is declared %s, and the extension cannot evaluate it to check that it fits: ', $display, $case, $backing), true);
                }
                if (($backing === 'int' && !is_int($value)) || ($backing === 'string' && !is_string($value))) {
                    return new ConstantRefusal(RefusalRule::BackingType, sprintf(
                        'The value of case %s::%s is %s, but the enum is backed by %s, so PHP throws a TypeError when it evaluates the enum. Fix the value or the backing type.',
                        $display,
                        $case,
                        PhpValues::describe($value),
                        $backing,
                    ));
                }
                $identity = PhpValues::canonical($value);
                if (isset($seen[$identity])) {
                    return new ConstantRefusal(RefusalRule::DuplicateCase, sprintf('The value of case %s::%s is the same as case %s, so PHP throws an Error when it evaluates the enum. Give each case its own value.', $display, $case, $seen[$identity]));
                }
                $seen[$identity] = $case;
            }
        }

        return null;
    }

    /**
     * @param callable(): mixed $evaluate the value, fitted to the type
     */
    private function typedOutcome(callable $evaluate, DeclaredType $type, Expr $initializer, ?string $namespace, string $what): ?ConstantRefusal
    {
        try {
            $evaluate();

            return null;
        } catch (ConstantRefusal $refusal) {
            self::$coverage['rule:' . $refusal->rule->value] = (self::$coverage['rule:' . $refusal->rule->value] ?? 0) + 1;
            if (in_array($refusal->rule, [RefusalRule::DeclaredType, RefusalRule::BackingType, RefusalRule::DuplicateCase], true)) {
                return $refusal;
            }

            return match ($refusal->failure()) {
                Failure::RunTime => null,
                Failure::CompileTime => $refusal,
                Failure::Conservative => $type->fitsKinds($this->kinds($initializer, $namespace))
                    ? null
                    : $refusal->wrap(sprintf('%s is declared %s, and the extension cannot evaluate its value to check that it fits: ', $what, $type->written), true),
            };
        }
    }

    // ----- Include part: checks 6, 12, 4, 9, 8, 10, 7 -----

    /**
     * @return array{?ConstantRefusal, list<string>} the first failure, and the classes the file's declarations need
     */
    public function includePart(CompiledFile $file): array
    {
        $key = LoadedFiles::key($file->path);
        $contents = sha1($file->code);
        if (isset($this->include[$key]) && $this->include[$key][0] === $contents) {
            $this->lookups->replay($this->include[$key][3]);

            return [$this->include[$key][1], $this->include[$key][2]];
        }
        [[$failure, $needs], $dependencies] = $this->lookups->capture(function () use ($file): array {
            $needs = $this->needs($file);
            $failure = $this->topLevelCode($file)
                ?? $this->declaredNames($file)
                ?? $this->globalConstants($file)[0]
                ?? $this->forEachClassLike($file, $this->ambiguousConstants(...))
                ?? $this->forEachClassLike($file, $this->composition(...))
                ?? $this->forEachClassLike($file, $this->linking(...))
                ?? $this->declarationOrder($file);

            return [$failure, array_values($needs)];
        });
        $this->include[$key] = [$contents, $failure, $needs, $dependencies];

        return [$failure, $needs];
    }

    /**
     * Check 6: every top-level statement is a declaration, a global constant, or output.
     */
    private function topLevelCode(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check6'] = (self::$coverage['check6'] ?? 0) + 1;
        foreach ($file->topLevel as [$statement]) {
            $accepted = $statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse
                || $statement instanceof Stmt\ClassLike || $statement instanceof Stmt\Function_ || $statement instanceof Stmt\Const_
                || $statement instanceof Stmt\InlineHTML || $statement instanceof Stmt\Nop || $statement instanceof Stmt\HaltCompiler
                || ($statement instanceof Stmt\Declare_ && $statement->stmts === null && count($statement->declares) === 1 && $statement->declares[0]->key->toLowerString() === 'strict_types');
            if (!$accepted) {
                return new ConstantRefusal(RefusalRule::TopLevelCode, sprintf(
                    'The statement on line %d runs when PHP includes the file, and the extension does not evaluate statements: it can throw, run the error handler, load other classes, or stop the file before a class declared after it. Declare the classes of that file unconditionally, and move other code to a file that declares no class.',
                    $statement->getStartLine(),
                ));
            }
        }

        return null;
    }

    /**
     * Check 12: a top-level declaration of a name that PHP already has when it reaches it. A class-like
     * or a function named like one built into PHP or an extension, or declared earlier in the same file,
     * stops the whole file with a fatal error; a global constant named like a built-in one, or declared
     * earlier in the same file, makes PHP raise the warning "Constant ... already defined" through the
     * error handler each time it includes the file; a class-like named like a reserved type, and a constant
     * named `true`, `false` or `null`, stop PHP while it compiles the file.
     * PHP compares class-like and function names in any case, and a constant by its namespace in lower
     * case and its own name as written. A name declared in two files is the duplicate-declarations
     * assumption (design section 5.3): it depends on which files the program includes.
     */
    private function declaredNames(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check12'] = (self::$coverage['check12'] ?? 0) + 1;
        /** @var array<string, array<string, int>> $declared kind => PHP's key of the name => line */
        $declared = ['class-like' => [], 'function' => [], 'constant' => []];
        foreach ($file->topLevel as [$statement]) {
            $names = [];
            if ($statement instanceof Stmt\ClassLike && $statement->namespacedName !== null) {
                $name = $statement->namespacedName->toString();
                $short = $statement->name?->toString() ?? $name;
                if (in_array(strtolower($short), self::RESERVED_CLASS_NAMES, true)) {
                    return new ConstantRefusal(RefusalRule::DeclaredName, sprintf(
                        '%s on line %d takes the name %s, which PHP reserves, so PHP stops the whole file when it compiles it. Rename the class-like.',
                        self::subject($statement),
                        $statement->getStartLine(),
                        $short,
                    ));
                }
                $names[] = ['class-like', $name, strtolower($name), self::subject($statement), $statement->getStartLine(), $this->builtinClassLike($name)];
            } elseif ($statement instanceof Stmt\Function_ && $statement->namespacedName !== null) {
                $name = $statement->namespacedName->toString();
                $names[] = ['function', $name, strtolower($name), sprintf('The function %s()', $name), $statement->getStartLine(), $this->builtinFunction($name)];
            } elseif ($statement instanceof Stmt\Const_) {
                foreach ($statement->consts as $const) {
                    $name = ($const->namespacedName ?? $const->name)->toString();
                    $short = $const->name->toString();
                    if (in_array(strtolower($short), ['true', 'false', 'null'], true)) {
                        return new ConstantRefusal(RefusalRule::DeclaredName, sprintf(
                            'The constant %s on line %d takes the name %s, which PHP reserves, so PHP stops the whole file when it compiles it. Rename the constant.',
                            $name,
                            $const->getStartLine(),
                            $short,
                        ));
                    }
                    $names[] = ['constant', $name, self::constantKey($name), sprintf('The constant %s', $name), $const->getStartLine(), $this->builtinConstant($name)];
                }
            }
            foreach ($names as [$kind, $name, $key, $subject, $line, $builtin]) {
                $consequence = $kind === 'constant'
                    ? sprintf('PHP raises the warning "Constant %s already defined" through the error handler each time it includes the file, and keeps the first value', $name)
                    : 'PHP stops the whole file with a fatal error when it declares it';
                if (isset($declared[$kind][$key])) {
                    return new ConstantRefusal(RefusalRule::DeclaredName, sprintf(
                        '%s on line %d is declared on line %d of the same file already, so %s. Declare it once.',
                        $subject,
                        $line,
                        $declared[$kind][$key],
                        $consequence,
                    ));
                }
                if ($builtin !== null) {
                    [$existing, $everywhere] = $builtin;

                    return new ConstantRefusal(RefusalRule::DeclaredName, sprintf(
                        '%s on line %d has the name of the %s %s, which is built into %s, so %s. Rename it, or declare it in a namespace.',
                        $subject,
                        $line,
                        $kind,
                        $existing,
                        $everywhere ? 'PHP' : 'an extension of PHP',
                        $everywhere ? $consequence : $consequence . ' where that extension is loaded',
                    ), overApproximated: !$everywhere);
                }
                $declared[$kind][$key] = $line;
            }
        }

        return null;
    }

    /**
     * The key under which PHP stores a constant: its namespace in lower case, its own name as written.
     */
    private static function constantKey(string $name): string
    {
        $slash = strrpos($name, '\\');

        return $slash === false ? $name : strtolower(substr($name, 0, $slash)) . substr($name, $slash);
    }

    /**
     * The class-like built into PHP or an extension that has this name, in any case, with whether every
     * PHP has it: from the process that runs PHPStan, and from PHPStan's stubs, which describe extensions
     * that process may not load. Null when neither knows one.
     *
     * @return array{string, bool}|null
     */
    private function builtinClassLike(string $name): ?array
    {
        if (class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false) || enum_exists($name, false)) {
            $reflection = new \ReflectionClass($name);
            if ($reflection->isInternal()) {
                return [$reflection->getName(), in_array($reflection->getExtensionName(), self::CORE_EXTENSIONS, true)];
            }
        }
        if ($this->lookups->hasClass($name)) {
            $class = $this->lookups->getClass($name);
            if ($class->isBuiltin()) {
                return [$class->getName(), false];
            }
        }

        return null;
    }

    /**
     * @return array{string, bool}|null as {@see builtinClassLike()}, for a function
     */
    private function builtinFunction(string $name): ?array
    {
        if (function_exists($name)) {
            $reflection = new \ReflectionFunction($name);
            if ($reflection->isInternal()) {
                return [$reflection->getName() . '()', in_array($reflection->getExtensionName(), self::CORE_EXTENSIONS, true)];
            }
        }
        $fq = new Node\Name\FullyQualified($name);
        if ($this->lookups->hasFunction($fq, null)) {
            $function = $this->lookups->getFunction($fq, null);
            if ($function->isBuiltin()) {
                return [$function->getName() . '()', false];
            }
        }

        return null;
    }

    /**
     * @return array{string, bool}|null as {@see builtinClassLike()}, for a constant, by PHP's key of its name
     */
    private function builtinConstant(string $name): ?array
    {
        $key = self::constantKey($name);
        if ($key === '__COMPILER_HALT_OFFSET__') {
            // PHP refuses to declare it, as if it were defined.
            return [$key, true];
        }
        if (self::$builtinConstants === null) {
            self::$builtinConstants = [];
            foreach (get_defined_constants(true) as $extension => $constants) {
                if ($extension === 'user') {
                    continue;
                }
                foreach (array_keys($constants) as $defined) {
                    self::$builtinConstants[self::constantKey($defined)] ??= [$defined, in_array($extension, self::CORE_EXTENSIONS, true)];
                }
            }
        }
        if (isset(self::$builtinConstants[$key])) {
            return self::$builtinConstants[$key];
        }
        $fq = new Node\Name\FullyQualified($name);
        if ($this->lookups->hasConstant($fq, null) && $this->lookups->getConstant($fq, null)->isBuiltin()->yes()) {
            return [$name, false];
        }

        return null;
    }

    /**
     * Check 4: each global constant is evaluated when PHP includes the file, with no class scope.
     *
     * @return array{?ConstantRefusal, array<string, string>} the first failure, and the classes the evaluations touched
     */
    private function globalConstants(CompiledFile $file): array
    {
        self::$coverage['check4'] = (self::$coverage['check4'] ?? 0) + 1;
        $key = LoadedFiles::key($file->path);
        $contents = sha1($file->code);
        if (isset($this->globals[$key]) && $this->globals[$key][0] === $contents) {
            $this->lookups->replay($this->globals[$key][3]);

            return [$this->globals[$key][1], $this->globals[$key][2]];
        }
        $touched = [];
        [$failure, $dependencies] = $this->lookups->capture(function () use ($file, &$touched): ?ConstantRefusal {
            foreach ($file->topLevel as [$statement, $namespace]) {
                if (!$statement instanceof Stmt\Const_) {
                    continue;
                }
                foreach ($statement->consts as $const) {
                    $subject = sprintf('The initializer of constant %s', ($const->namespacedName ?? $const->name)->toString());
                    try {
                        [, $more] = $this->evaluator->collect(fn (): mixed => $this->evaluator->interpreter()->evaluate($const->value, new EvaluationScope(null, null, $namespace), $subject));
                        $touched += $more;
                        foreach ($more as $class) {
                            if ($this->lookups->hasClass($class) && $this->lookups->getClass($class)->isBackedEnum()) {
                                $this->evaluator->enum($class);
                            }
                        }
                    } catch (ConstantRefusal $refusal) {
                        return $refusal->wrap(sprintf('%s runs when PHP includes the file, and is refused: ', $subject), true, true);
                    }
                }
            }

            return null;
        });
        $this->globals[$key] = [$contents, $failure, $touched, $dependencies];

        return [$failure, $touched];
    }

    /**
     * @param callable(Stmt\ClassLike, ClassReflection|null): ?ConstantRefusal $check
     */
    private function forEachClassLike(CompiledFile $file, callable $check): ?ConstantRefusal
    {
        foreach ($file->topLevel as [$statement]) {
            if ($statement instanceof Stmt\ClassLike && $statement->namespacedName !== null) {
                try {
                    $failure = $check($statement, $this->resolvable($statement));
                } catch (InvariantViolation $violation) {
                    throw $violation;
                } catch (ConstantRefusal $refusal) {
                    $failure = $refusal;
                } catch (Throwable $thrown) {
                    $failure = new ConstantRefusal(RefusalRule::Unresolved, sprintf(
                        '%s needs a class-like that cannot be read (%s), so PHP throws a "not found" Error while it includes the file. Fix the name, or let PHPStan see the file that declares it.',
                        self::subject($statement),
                        $thrown->getMessage(),
                    ));
                }
                if ($failure !== null) {
                    return $failure;
                }
            }
        }

        return null;
    }

    /**
     * Check 9: a constant inherited from two different declaring classes is rejected when PHP links the class.
     */
    private function ambiguousConstants(Stmt\ClassLike $classLike, ?ClassReflection $class): ?ConstantRefusal
    {
        self::$coverage['check9'] = (self::$coverage['check9'] ?? 0) + 1;
        [$parentName, $interfaces] = CompiledFile::needs($classLike);
        $own = CompiledFile::constantNames($classLike);
        foreach ($this->traitsOf($classLike) as $trait) {
            $own = [...$own, ...array_keys($this->evaluator->betterClass($trait)->getConstants())];
        }
        $sources = [];
        $collect = function (string $name, bool $parent) use (&$sources, $own): void {
            if (!$this->lookups->hasClass($name)) {
                return;
            }
            foreach ($this->evaluator->betterClass($this->lookups->getClass($name))->getConstants() as $constant => $reflection) {
                if (in_array($constant, $own, true) || ($parent && $reflection->isPrivate())) {
                    continue;
                }
                $declaring = $reflection->getDeclaringClass()->isTrait() ? $reflection->getImplementingClass() : $reflection->getDeclaringClass();
                $sources[$constant][strtolower($declaring->getName())] = $declaring->getName();
            }
        };
        if ($parentName !== null) {
            $collect($parentName, true);
        }
        foreach ($interfaces as $interface) {
            $collect($interface, false);
        }
        foreach ($sources as $constant => $declaring) {
            if (count($declaring) > 1) {
                [$a, $b] = array_values($declaring);

                return new ConstantRefusal(RefusalRule::AmbiguousConstant, sprintf(
                    '%s inherits both %s::%s and %s::%s, which PHP rejects as ambiguous when it declares %s. Declare %s in %s, or remove one of the two.',
                    self::subject($classLike),
                    $a,
                    $constant,
                    $b,
                    $constant,
                    self::name($classLike),
                    $constant,
                    self::name($classLike),
                ));
            }
        }

        return null;
    }

    /**
     * Check 8: PHP evaluates and compares the members that two parts of a trait composition declare.
     */
    private function composition(Stmt\ClassLike $classLike, ?ClassReflection $class): ?ConstantRefusal
    {
        self::$coverage['check8'] = (self::$coverage['check8'] ?? 0) + 1;
        if ($class === null || $classLike->getTraitUses() === []) {
            return null;
        }
        $constants = CompiledFile::constantNames($classLike);
        $properties = array_column(CompiledFile::properties($classLike), 0);
        foreach ($class->getTraits(true) as $trait) {
            $better = $this->evaluator->betterClass($trait);
            $constants = [...$constants, ...array_keys($better->getImmediateConstants())];
            $properties = [...$properties, ...array_keys($better->getImmediateProperties())];
        }
        foreach (array_unique($constants) as $name) {
            $failure = $this->evaluator->overlapIn($class, 'constant', $name);
            if ($failure !== null) {
                return $failure;
            }
        }
        foreach (array_unique($properties) as $name) {
            $failure = $this->evaluator->overlapIn($class, 'property', $name);
            if ($failure !== null) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * @return list<ClassReflection> the traits a class-like uses, recursively, as resolved
     */
    private function traitsOf(Stmt\ClassLike $classLike): array
    {
        $found = [];
        $pending = [];
        foreach (CompiledFile::needs($classLike)[2] as [$names]) {
            foreach ($names as $name) {
                $pending[] = $name;
            }
        }
        while (($name = array_shift($pending)) !== null) {
            if (isset($found[strtolower($name)]) || !$this->lookups->hasClass($name)) {
                continue;
            }
            $trait = $this->lookups->getClass($name);
            if (!$trait->isTrait()) {
                continue;
            }
            $found[strtolower($name)] = $trait;
            foreach ($trait->getTraits() as $inner) {
                $pending[] = $inner->getName();
            }
        }

        return array_values($found);
    }

    /**
     * Check 10: the linking of a class-like is accepted only for the declaration features the extension
     * knows PHP accepts; the rest is refused, `link-error` where PHP rejects the declaration and
     * `link-unmodelled` where PHP checks something the extension does not model.
     */
    private function linking(Stmt\ClassLike $classLike, ?ClassReflection $class): ?ConstantRefusal
    {
        self::$coverage['check10'] = (self::$coverage['check10'] ?? 0) + 1;
        $subject = self::subject($classLike);
        $x = self::name($classLike);
        $error = static fn (string $reason, string $fix, bool $isError = false): ConstantRefusal => new ConstantRefusal(
            RefusalRule::LinkError,
            sprintf('%s %s, which PHP rejects with %s when it declares %s. %s', $subject, $reason, $isError ? 'an Error' : 'a fatal error', $x, $fix),
        );
        $unmodelled = static fn (string $reason, string $fix): ConstantRefusal => new ConstantRefusal(
            RefusalRule::LinkUnmodelled,
            sprintf('%s %s, which PHP checks when it declares %s, and can reject with a fatal error, in a way the extension does not model. %s', $subject, $reason, $x, $fix),
        );

        // Condition 1: trait uses.
        [$parentName, $interfaces, $uses] = CompiledFile::needs($classLike);
        foreach ($uses as [$names, $adapted]) {
            foreach ($names as $name) {
                if ($this->lookups->hasClass($name) && !$this->lookups->getClass($name)->isTrait()) {
                    $display = $this->lookups->getClass($name)->getDisplayName();

                    return $error(sprintf('uses %s, which is not a trait', $display), sprintf('Use a trait in the use statement, or extend or implement %s instead.', $display), true);
                }
            }
            if ($adapted) {
                return $unmodelled('adapts its traits with insteadof or as', sprintf('Use the traits without adaptations, or declare the methods in %s.', $x));
            }
        }
        $traits = $this->traitsOf($classLike);
        $isEnum = $classLike instanceof Stmt\Enum_;
        $backed = $isEnum && $classLike->scalarType !== null;

        // Condition 2: methods, with rule M.
        $failure = $this->methods($classLike, $parentName, $interfaces, $uses, $isEnum, $backed, $error, $unmodelled);
        if ($failure !== null) {
            return $failure;
        }

        // Condition 3: enums.
        if ($isEnum) {
            foreach ($traits as $trait) {
                $better = $this->evaluator->betterClass($trait);
                foreach (array_keys($better->getImmediateProperties()) as $property) {
                    if ($property === 'name' || ($backed && $property === 'value')) {
                        return $unmodelled(
                            sprintf('is an enum and uses the trait %s, which declares the property $%s that every %s has', $trait->getDisplayName(), $property, $backed ? 'backed enum' : 'enum'),
                            sprintf('Remove $%s from the trait, or do not use %s in the enum.', $property, $trait->getDisplayName()),
                        );
                    }

                    return $error(
                        sprintf('is an enum and uses the trait %s, which declares the property $%s', $trait->getDisplayName(), $property),
                        sprintf('Move $%s out of the trait, or do not use %s in the enum.', $property, $trait->getDisplayName()),
                    );
                }
                foreach (array_keys($better->getImmediateMethods()) as $method) {
                    $lower = strtolower($method);
                    if (in_array($lower, self::ENUM_FORBIDDEN_MAGIC, true)) {
                        return $error(
                            sprintf('is an enum and uses the trait %s, which declares the magic method %s()', $trait->getDisplayName(), $method),
                            sprintf('Remove %s() from the trait, or do not use %s in the enum.', $method, $trait->getDisplayName()),
                        );
                    }
                    if (str_starts_with($lower, '__') && !in_array($lower, ['__call', '__callstatic', '__invoke'], true)) {
                        return $unmodelled(
                            sprintf('is an enum and uses the trait %s, which declares the method %s()', $trait->getDisplayName(), $method),
                            sprintf('Rename %s(), or do not use %s in the enum.', $method, $trait->getDisplayName()),
                        );
                    }
                }
            }
        }

        // Condition 4: readonly classes.
        if ($classLike instanceof Stmt\Class_ && $classLike->isReadonly()) {
            foreach ($traits as $trait) {
                foreach ($this->evaluator->betterClass($trait)->getImmediateProperties() as $property) {
                    if (!$property->isReadOnly()) {
                        return $error(
                            sprintf('is a readonly class and uses the trait %s, whose property $%s is not readonly', $trait->getDisplayName(), $property->getName()),
                            sprintf('Declare $%s readonly, or remove readonly from %s.', $property->getName(), $x),
                        );
                    }
                }
            }
        }

        // Condition 5: interface lists.
        $written = [];
        foreach ($interfaces as $interface) {
            $lower = strtolower(ltrim($interface, '\\'));
            if (isset($written[$lower])) {
                return $error(sprintf('names the interface %s twice', $interface), sprintf('Name %s once.', $interface));
            }
            $written[$lower] = true;
            if (($isEnum && $lower === 'unitenum') || ($backed && $lower === 'backedenum')) {
                return $error(sprintf('names %s, which every %s implements already', $interface, $lower === 'unitenum' ? 'enum' : 'backed enum'), 'Remove it from the list.');
            }
        }

        // Condition 6: built-in interfaces.
        $all = [];
        $ancestors = [];
        foreach ($interfaces as $interface) {
            if ($this->lookups->hasClass($interface)) {
                $reflection = $this->lookups->getClass($interface);
                $all[strtolower($reflection->getName())] = $reflection;
                foreach ($reflection->getInterfaces() as $inner) {
                    $all[strtolower($inner->getName())] = $inner;
                }
            }
        }
        if ($parentName !== null && $this->lookups->hasClass($parentName)) {
            $parent = $this->lookups->getClass($parentName);
            foreach ($parent->getInterfaces() as $inner) {
                $all[strtolower($inner->getName())] = $inner;
            }
            $ancestors = array_map('strtolower', [$parent->getName(), ...$parent->getParentClassesNames()]);
        }
        foreach ($all as $lower => $interface) {
            if ($interface->isBuiltin() && !in_array($lower, self::MODELLED_INTERFACES, true)) {
                return $unmodelled(
                    sprintf('implements %s, an interface built into PHP or an extension', $interface->getDisplayName()),
                    sprintf('Keep classes that implement %s out of the files that verified code reads constants from, creates objects of, or calls static methods of.', $interface->getDisplayName()),
                );
            }
        }
        if ($isEnum) {
            $all['unitenum'] = true;
            if ($backed) {
                $all['backedenum'] = true;
            }
        }
        if (!$classLike instanceof Stmt\Interface_) {
            $abstract = $classLike instanceof Stmt\Class_ && $classLike->isAbstract();
            if (isset($all['unitenum']) && !$isEnum) {
                return $error('implements UnitEnum but is not an enum', 'Implement it only in an enum.');
            }
            if (isset($all['backedenum']) && !$backed) {
                return $error('implements BackedEnum but is not a backed enum', 'Implement it only in a backed enum.');
            }
            if (isset($all['traversable']) && !isset($all['iterator']) && !isset($all['iteratoraggregate']) && !$abstract) {
                return $error('implements Traversable without Iterator or IteratorAggregate', 'Implement Iterator or IteratorAggregate instead.');
            }
            if (isset($all['iterator'], $all['iteratoraggregate'])) {
                return $error('implements both Iterator and IteratorAggregate', 'Implement only one of them.');
            }
            if (isset($all['throwable']) && array_intersect($ancestors, ['exception', 'error']) === []) {
                return $error('implements Throwable without extending Exception or Error', 'Extend Exception or Error instead.');
            }
            if (isset($all['datetimeinterface']) && array_intersect($ancestors, ['datetime', 'datetimeimmutable']) === []) {
                return $error('implements DateTimeInterface without extending DateTime or DateTimeImmutable', 'Extend DateTimeImmutable instead.');
            }
        }

        // Condition 7: plain properties.
        $plain = static function (string $who, string $name, bool $hooks, bool $asymmetric, bool $final, bool $abstract, bool $interface) use ($unmodelled, $x): ?ConstantRefusal {
            $feature = match (true) {
                $interface => null,
                $hooks => 'a hook',
                $asymmetric => 'asymmetric visibility',
                $final => 'the final modifier',
                $abstract => 'the abstract modifier',
                default => false,
            };
            if ($feature === false) {
                return null;
            }

            return $unmodelled(
                $feature === null ? sprintf('%s the interface property $%s', $who, $name) : sprintf('%s the property $%s with %s', $who, $name, $feature),
                sprintf('Declare $%s as a property without these PHP 8.4 features, or keep %s out of the files that verified code reads.', $name, $x),
            );
        };
        foreach ($classLike->stmts as $statement) {
            if ($statement instanceof Stmt\Property) {
                foreach ($statement->props as $item) {
                    $failure = $plain('declares', $item->name->toString(), $statement->hooks !== [], ($statement->flags & Modifiers::VISIBILITY_SET_MASK) !== 0, ($statement->flags & Modifiers::FINAL) !== 0, ($statement->flags & Modifiers::ABSTRACT) !== 0, $classLike instanceof Stmt\Interface_);
                    if ($failure !== null) {
                        return $failure;
                    }
                }
            }
            if ($statement instanceof Stmt\ClassMethod && $statement->name->toLowerString() === '__construct') {
                foreach ($statement->params as $param) {
                    if ($param->flags !== 0 && ($param->hooks !== [] || ($param->flags & (Modifiers::VISIBILITY_SET_MASK | Modifiers::FINAL)) !== 0) && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        return $plain('declares', $param->var->name, $param->hooks !== [], ($param->flags & Modifiers::VISIBILITY_SET_MASK) !== 0, ($param->flags & Modifiers::FINAL) !== 0, false, false);
                    }
                }
            }
        }
        $userAncestors = $traits;
        if ($parentName !== null && $this->lookups->hasClass($parentName)) {
            $parent = $this->lookups->getClass($parentName);
            $userAncestors = [...$userAncestors, $parent, ...$parent->getParents(), ...$parent->getTraits(true)];
            foreach ($parent->getParents() as $grand) {
                $userAncestors = [...$userAncestors, ...$grand->getTraits(true)];
            }
        }
        foreach ($all as $interface) {
            if ($interface instanceof ClassReflection) {
                $userAncestors[] = $interface;
            }
        }
        foreach ($userAncestors as $ancestor) {
            if ($ancestor->isBuiltin()) {
                continue;
            }
            foreach ($this->evaluator->betterClass($ancestor)->getImmediateProperties() as $property) {
                // A readonly property is protected(set) implicitly, which is the plain form.
                $asymmetric = $property->isPrivateSet() || ($property->isProtectedSet() && !$property->isReadOnly());
                $failure = $plain('gets from ' . $ancestor->getDisplayName(), $property->getName(), $property->hasHooks(), $asymmetric, $property->isFinal(), $property->isAbstract(), $ancestor->isInterface());
                if ($failure !== null) {
                    return $failure;
                }
            }
        }

        return null;
    }

    /**
     * Condition 2 of check 10 with rule M: a method name that two distinct class-likes supply, where the
     * class-like has no declaration of its own that PHPStan checks against them.
     *
     * @param list<string> $interfaces
     * @param list<array{list<string>, bool}> $uses
     * @param callable(string, string, bool=): ConstantRefusal $error
     * @param callable(string, string): ConstantRefusal $unmodelled
     */
    private function methods(Stmt\ClassLike $classLike, ?string $parentName, array $interfaces, array $uses, bool $isEnum, bool $backed, callable $error, callable $unmodelled): ?ConstantRefusal
    {
        $x = self::name($classLike);
        $own = CompiledFile::methodNames($classLike);
        $builtins = $isEnum ? ($backed ? ['cases', 'from', 'tryfrom'] : ['cases']) : [];

        /** @var array<string, array<string, array{string, bool}>> $supplied method => declaring trait => [display, abstract] */
        $supplied = [];
        foreach ($uses as [$names]) {
            foreach ($names as $name) {
                if (!$this->lookups->hasClass($name)) {
                    continue;
                }
                foreach ($this->traitMethods($this->lookups->getClass($name), []) as $method => $declarations) {
                    foreach ($declarations as $declaring => $declaration) {
                        $supplied[$method][$declaring] = $declaration;
                    }
                }
            }
        }

        /** @var array<string, array<string, string>> $sources method => declaring class-like => display */
        $sources = [];
        foreach ($own as $method) {
            $sources[$method][strtolower($x)] = $x;
        }
        foreach ($supplied as $method => $declarations) {
            foreach ($declarations as $declaring => [$display]) {
                $sources[$method][$declaring] = $display;
            }
        }
        foreach ($builtins as $method) {
            $sources[$method][strtolower($x)] = $x;
        }
        $parent = $parentName !== null && $this->lookups->hasClass($parentName) ? $this->lookups->getClass($parentName) : null;
        if ($parent !== null) {
            foreach ($this->evaluator->betterClass($parent)->getMethods() as $method) {
                $declaring = $method->getDeclaringClass();
                $sources[strtolower($method->getName())][strtolower($declaring->getName())] = $declaring->getName();
            }
        }
        foreach ($interfaces as $name) {
            if (!$this->lookups->hasClass($name)) {
                continue;
            }
            $interface = $this->lookups->getClass($name);
            $lower = strtolower($interface->getName());
            if (($isEnum && in_array($lower, ['unitenum', 'backedenum'], true)) || ($parent !== null && $parent->implementsInterface($interface->getName()))) {
                continue;
            }
            foreach ($this->evaluator->betterClass($interface)->getMethods() as $method) {
                $declaring = $method->getDeclaringClass();
                $sources[strtolower($method->getName())][strtolower($declaring->getName())] = $declaring->getName();
            }
        }

        foreach ($supplied as $method => $declarations) {
            $concrete = array_filter($declarations, static fn (array $declaration): bool => !$declaration[1]);
            if (!in_array($method, $own, true) && !in_array($method, $builtins, true) && count($concrete) >= 2) {
                [$a, $b] = array_values(array_map(static fn (array $declaration): string => $declaration[0], $concrete));

                return $error(sprintf('gets the method %s() from both %s and %s', $method, $a, $b), sprintf('Declare %s() in %s, or use one of the two traits.', $method, $x));
            }
        }

        $isTrait = $classLike instanceof Stmt\Trait_;
        foreach ($sources as $method => $declaring) {
            if (count($declaring) < 2) {
                continue;
            }
            $traitDeclarations = $supplied[$method] ?? [];
            $hasNode = in_array($method, $own, true)
                || (count($traitDeclarations) === 1 && !array_values($traitDeclarations)[0][1]);
            if ($hasNode && !$isTrait) {
                continue;
            }
            $names = array_values($declaring);
            $abstractTrait = null;
            foreach ($traitDeclarations as [$display, $abstract]) {
                if ($abstract) {
                    $abstractTrait = $display;
                }
            }
            if ($isEnum && in_array($method, $builtins, true) && $abstractTrait !== null) {
                return $unmodelled(
                    sprintf('gets the abstract method %s() from %s next to the built-in method %s() of every %s', $method, $abstractTrait, $method, $backed ? 'backed enum' : 'enum'),
                    sprintf('Remove the abstract method %s() from %s, or do not use %s in the enum.', $method, $abstractTrait, $abstractTrait),
                );
            }
            if ($isEnum && in_array($method, $builtins, true)) {
                return $unmodelled(
                    sprintf('implements an interface that declares the method %s() that every %s has', $method, $backed ? 'backed enum' : 'enum'),
                    sprintf('Rename %s() in the interface, or do not implement it in the enum.', $method),
                );
            }
            if ($isTrait && $abstractTrait !== null && in_array($method, $own, true)) {
                return $unmodelled(
                    sprintf('declares the method %s() and gets the abstract method %s() from %s', $method, $method, $abstractTrait),
                    sprintf('Remove the abstract method %s() from %s, or do not declare %s() in %s.', $method, $abstractTrait, $method, $x),
                );
            }
            if ($abstractTrait !== null && $parent !== null) {
                return $unmodelled(
                    sprintf('gets the abstract method %s() from %s next to the method %s() that %s inherits', $method, $abstractTrait, $method, $x),
                    sprintf('Declare %s() in %s, or remove the abstract method from %s.', $method, $x, $abstractTrait),
                );
            }
            if ($parent !== null && $traitDeclarations === [] && !in_array($method, $own, true)) {
                return $unmodelled(
                    sprintf('inherits the method %s() from %s and gets it from %s', $method, $names[0], $names[1]),
                    sprintf('Declare %s() in %s.', $method, $x),
                );
            }

            return $unmodelled(
                sprintf('gets the method %s() from both %s and %s', $method, $names[0], $names[1]),
                $traitDeclarations !== []
                    ? sprintf('Declare %s() in %s, or remove the abstract method from %s.', $method, $x, $abstractTrait ?? $names[1])
                    : sprintf('Declare %s() in %s, or implement one of the two interfaces.', $method, $x),
            );
        }

        return null;
    }

    /**
     * The methods a trait supplies: its own, and otherwise those of its traits, recursively.
     *
     * @param array<string, true> $visiting
     * @return array<string, array<string, array{string, bool}>> method => declaring trait => [display, abstract]
     */
    private function traitMethods(ClassReflection $trait, array $visiting): array
    {
        $key = strtolower($trait->getName());
        if (isset($visiting[$key]) || !$trait->isTrait()) {
            return [];
        }
        $visiting[$key] = true;
        $methods = [];
        foreach ($this->evaluator->betterClass($trait)->getImmediateMethods() as $method) {
            $methods[strtolower($method->getName())][$key] = [$trait->getDisplayName(), $method->isAbstract()];
        }
        foreach ($trait->getTraits() as $inner) {
            foreach ($this->traitMethods($inner, $visiting) as $method => $declarations) {
                if (!isset($methods[$method]) || $this->ownDeclares($trait, $method) === false) {
                    foreach ($declarations as $declaring => $declaration) {
                        $methods[$method][$declaring] = $declaration;
                    }
                }
            }
        }

        return $methods;
    }

    private function ownDeclares(ClassReflection $trait, string $method): bool
    {
        foreach ($this->evaluator->betterClass($trait)->getImmediateMethods() as $own) {
            if (strtolower($own->getName()) === $method) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check 7: each declaration needs only class-likes declared before it in the file, built in, or
     * declared at the top level of another file that does not need this one back.
     */
    private function declarationOrder(CompiledFile $file): ?ConstantRefusal
    {
        self::$coverage['check7'] = (self::$coverage['check7'] ?? 0) + 1;
        $declaredSoFar = [];
        $graph = new NeedGraph(fn (string $path): array => $this->edges($path));
        $here = LoadedFiles::key($file->path);
        [, $globalTouched] = $this->globalConstants($file);
        foreach ($file->topLevel as [$statement]) {
            $points = [];
            if ($statement instanceof Stmt\ClassLike && $statement->namespacedName !== null) {
                [$parent, $interfaces, $uses] = CompiledFile::needs($statement);
                $needs = [...($parent === null ? [] : [$parent]), ...$interfaces];
                foreach ($uses as [$names]) {
                    $needs = [...$needs, ...$names];
                }
                $points[] = [self::subject($statement), $needs];
            } elseif ($statement instanceof Stmt\Const_) {
                foreach ($statement->consts as $const) {
                    $points[] = [sprintf('The initializer of constant %s', ($const->namespacedName ?? $const->name)->toString()), array_values($globalTouched)];
                }
            }
            foreach ($points as [$subject, $needs]) {
                foreach ($needs as $need) {
                    $failure = $this->need($file, $here, $graph, $subject, $need, $declaredSoFar);
                    if ($failure !== null) {
                        return $failure;
                    }
                }
            }
            if ($statement instanceof Stmt\ClassLike && $statement->namespacedName !== null) {
                $declaredSoFar[strtolower($statement->namespacedName->toString())] = true;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $declaredSoFar
     */
    private function need(CompiledFile $file, string $here, NeedGraph $graph, string $subject, string $need, array $declaredSoFar): ?ConstantRefusal
    {
        if (!$this->lookups->hasClass($need)) {
            return new ConstantRefusal(RefusalRule::Unresolved, sprintf(
                '%s needs %s, which cannot be resolved, so PHP throws a "not found" Error while it includes the file. Fix the name, or let PHPStan see the file that declares it.',
                $subject,
                ltrim($need, '\\'),
            ));
        }
        $class = $this->lookups->getClass($need);
        if ($class->isBuiltin()) {
            return null;
        }
        $display = $class->getDisplayName();
        $inThisFile = $file->declarations($class->getName());
        if ($inThisFile !== []) {
            if (isset($declaredSoFar[strtolower($class->getName())])) {
                return null;
            }
            foreach ($inThisFile as [, , $topLevel]) {
                if ($topLevel) {
                    return new ConstantRefusal(RefusalRule::DeclarationOrder, sprintf(
                        '%s needs %s, which is declared later in the same file, so PHP may not have declared %s yet when it reaches that point, and then throws a "not found" Error while it includes the file. Declare %s before it, or in a file of its own.',
                        $subject,
                        $display,
                        $display,
                        $display,
                    ));
                }
            }

            return self::insideFunction($subject, $display, $file->path);
        }
        $path = $class->getFileName();
        if ($path === null) {
            return null;
        }
        $other = $this->evaluator->file($path);
        if (is_string($other)) {
            return new ConstantRefusal(RefusalRule::FileUnreadable, sprintf('the extension cannot read that file: %s. Fix the file so that it can be read and parsed.', $other));
        }
        if (!$this->declaredAtTopLevel($other, $class->getName())) {
            return self::insideFunction($subject, $display, $path);
        }
        $target = LoadedFiles::key($path);
        if ($target !== $here && $graph->reaches($target, $here)) {
            return new ConstantRefusal(RefusalRule::DeclarationOrder, sprintf(
                '%s needs %s, declared in %s, and loading that file needs this file again, so PHP throws a "not found" Error when one of these classes is loaded first. Move the classes so that the two files do not need each other.',
                $subject,
                $display,
                $path,
            ));
        }

        return null;
    }

    private static function insideFunction(string $subject, string $display, string $path): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::DeclarationOrder, sprintf(
            '%s needs %s, which %s declares only inside a function, so PHP has not declared it unless that function has run, and throws a "not found" Error. Declare %s at the top level of its file.',
            $subject,
            $display,
            $path,
            $display,
        ));
    }

    /** @var array<string, array{list<string>, Dependencies}> path key => [the files its declarations need, what computing them read] */
    private array $edges = [];

    /**
     * The other files the top-level declarations of a file need: the edges of the need graph.
     * Every call records what computing the edges read, also when they come from the memo: the file
     * that asks is checked against these edges, so its result depends on the files that decide them.
     *
     * @return list<string>
     */
    private function edges(string $key): array
    {
        if (isset($this->edges[$key])) {
            $this->lookups->replay($this->edges[$key][1]);

            return $this->edges[$key][0];
        }
        // The in-progress entry: a file reached again while its own edges are computed has none yet.
        $this->edges[$key] = [[], new Dependencies()];
        try {
            [$edges, $dependencies] = $this->lookups->capture(function () use ($key): array {
                $file = $this->evaluator->file($key);
                if (is_string($file)) {
                    return [];
                }
                $edges = [];
                foreach ($this->needs($file) as $need) {
                    $path = $this->lookups->getClass($need)->getFileName();
                    if ($path !== null && LoadedFiles::key($path) !== $key) {
                        $edges[LoadedFiles::key($path)] = true;
                    }
                }

                return array_keys($edges);
            });
        } catch (Throwable $error) {
            unset($this->edges[$key]);

            throw $error;
        }
        $this->edges[$key] = [$edges, $dependencies];

        return $edges;
    }

    /**
     * The resolved, user-declared classes that the file's declarations and global constants need.
     *
     * @return array<string, string>
     */
    private function needs(CompiledFile $file): array
    {
        $needs = [];
        foreach ($file->topLevel as [$statement]) {
            if ($statement instanceof Stmt\ClassLike) {
                [$parent, $interfaces, $uses] = CompiledFile::needs($statement);
                $names = [...($parent === null ? [] : [$parent]), ...$interfaces];
                foreach ($uses as [$used]) {
                    $names = [...$names, ...$used];
                }
                foreach ($names as $name) {
                    if ($this->lookups->hasClass($name) && !$this->lookups->getClass($name)->isBuiltin()) {
                        $needs[strtolower($name)] = $this->lookups->getClass($name)->getName();
                    }
                }
            }
        }
        foreach ($this->globalConstants($file)[1] as $class) {
            $needs[strtolower($class)] = $class;
        }

        return $needs;
    }

    // ----- Helpers -----

    /**
     * Visits every node of the file with its enclosing class-like and namespace.
     *
     * @param callable(Node, Stmt\ClassLike|null, string|null): void $visit
     */
    private function walk(CompiledFile $file, callable $visit): void
    {
        $inner = static function (Node $node, ?Stmt\ClassLike $classLike, ?string $namespace) use (&$inner, $visit): void {
            if ($node instanceof Stmt\ClassLike) {
                $classLike = $node;
            }
            $visit($node, $classLike, $namespace);
            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->$name;
                foreach (is_array($child) ? $child : [$child] as $part) {
                    if ($part instanceof Node) {
                        $inner($part, $classLike, $namespace);
                    }
                }
            }
        };
        foreach ($file->topLevel as [$statement, $namespace]) {
            $inner($statement, null, $namespace);
        }
    }

    private function scopeFor(?Stmt\ClassLike $classLike, ?string $namespace): EvaluationScope
    {
        $class = $classLike === null ? null : $this->resolvable($classLike);
        if ($class === null) {
            return new EvaluationScope(null, null, $namespace);
        }

        return new EvaluationScope($class->getName(), $class->getParentClass()?->getName(), $namespace, $class->isTrait());
    }

    /**
     * The reflection of a named class-like of the file, when PHPStan resolves it to this declaration.
     */
    private function resolvable(Stmt\ClassLike $classLike): ?ClassReflection
    {
        $name = $classLike->namespacedName?->toString();
        if ($name === null || !$this->lookups->hasClass($name)) {
            return null;
        }

        return $this->lookups->getClass($name);
    }

    private static function name(?Stmt\ClassLike $classLike): string
    {
        return $classLike?->namespacedName?->toString() ?? 'class@anonymous';
    }

    private static function subject(Stmt\ClassLike $classLike): string
    {
        return match (true) {
            $classLike instanceof Stmt\Interface_ => 'The interface ',
            $classLike instanceof Stmt\Trait_ => 'The trait ',
            $classLike instanceof Stmt\Enum_ => 'The enum ',
            default => 'The class ',
        } . self::name($classLike);
    }
}

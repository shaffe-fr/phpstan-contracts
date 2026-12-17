<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * Evaluates one initializer as PHP does, over an explicit grammar: every production below has an operand
 * rule, and anything else is refused (`outside-grammar`). There is no other way for an initializer to be
 * accepted, so a shape PHP evaluates differently cannot slip through: it is either modelled here exactly,
 * or refused.
 */
final class InitializerInterpreter
{
    public const MAX_NODES = 200_000;

    /**
     * The built-in constants an initializer may read, with {@see MATH_CONSTANTS}: those whose value is
     * the same on every 64-bit build of PHP (the project supports 64-bit PHP only). The math constants
     * are decimal literals in php-src (ext/standard/php_math.h, or the C library's math.h with the same
     * digits), which round to the same double everywhere.
     */
    public const BUILTIN_CONSTANTS = [
        'PHP_INT_MAX' => PHP_INT_MAX,
        'PHP_INT_MIN' => PHP_INT_MIN,
        'PHP_INT_SIZE' => 8,
        'PHP_FLOAT_EPSILON' => PHP_FLOAT_EPSILON,
        'PHP_FLOAT_MAX' => PHP_FLOAT_MAX,
        'PHP_FLOAT_MIN' => PHP_FLOAT_MIN,
        'PHP_FLOAT_DIG' => 15,
        'NAN' => NAN,
        'INF' => INF,
    ];

    /**
     * The math constants, as the bits of the double their php-src literal rounds to, so that the value
     * does not come from the machine that runs PHPStan; InitializerInterpreterTest compares them with PHP.
     */
    public const MATH_CONSTANTS = [
        'M_PI' => '400921fb54442d18',
        'M_E' => '4005bf0a8b145769',
        'M_LOG2E' => '3ff71547652b82fe',
        'M_LOG10E' => '3fdbcb7b1526e50e',
        'M_LN2' => '3fe62e42fefa39ef',
        'M_LN10' => '40026bb1bbb55516',
        'M_PI_2' => '3ff921fb54442d18',
        'M_PI_4' => '3fe921fb54442d18',
        'M_1_PI' => '3fd45f306dc9c883',
        'M_2_PI' => '3fe45f306dc9c883',
        'M_2_SQRTPI' => '3ff20dd750429b6d',
        'M_SQRT2' => '3ff6a09e667f3bcd',
        'M_SQRT1_2' => '3fe6a09e667f3bcd',
        'M_LNPI' => '3ff250d048e7a1bd',
        'M_EULER' => '3fe2788cfc6fb619',
        'M_SQRTPI' => '3ffc5bf891b4ef6b',
        'M_SQRT3' => '3ffbb67ae8584caa',
    ];

    /**
     * The binary operators of the grammar, as exact classes: a subclass of BinaryOp that php-parser adds,
     * such as the pipe of PHP 8.5, is refused by the interpreter and by the syntax pass until it is listed.
     */
    public const BINARY_OPERATORS = [
        BinaryOp\BitwiseAnd::class, BinaryOp\BitwiseOr::class, BinaryOp\BitwiseXor::class, BinaryOp\BooleanAnd::class,
        BinaryOp\BooleanOr::class, BinaryOp\Coalesce::class, BinaryOp\Concat::class, BinaryOp\Div::class, BinaryOp\Equal::class,
        BinaryOp\Greater::class, BinaryOp\GreaterOrEqual::class, BinaryOp\Identical::class, BinaryOp\LogicalAnd::class,
        BinaryOp\LogicalOr::class, BinaryOp\LogicalXor::class, BinaryOp\Minus::class, BinaryOp\Mod::class, BinaryOp\Mul::class,
        BinaryOp\NotEqual::class, BinaryOp\NotIdentical::class, BinaryOp\Plus::class, BinaryOp\Pow::class, BinaryOp\ShiftLeft::class,
        BinaryOp\ShiftRight::class, BinaryOp\Smaller::class, BinaryOp\SmallerOrEqual::class, BinaryOp\Spaceship::class,
    ];

    /** The magic constants, which PHP accepts in every constant expression. */
    public const MAGIC_CONSTANTS = [
        Scalar\MagicConst\Class_::class, Scalar\MagicConst\Dir::class, Scalar\MagicConst\File::class, Scalar\MagicConst\Function_::class,
        Scalar\MagicConst\Line::class, Scalar\MagicConst\Method::class, Scalar\MagicConst\Namespace_::class, Scalar\MagicConst\Property::class,
        Scalar\MagicConst\Trait_::class,
    ];

    /**
     * The node classes the syntax pass accepts in a constant expression, each under the conditions that
     * {@see unsupportedNode()} checks for it. They are exact classes, never a parent class, so a node class
     * that php-parser adds is refused until it is listed here.
     */
    public const SYNTAX_PRODUCTIONS = [
        Scalar\Int_::class, Scalar\Float_::class, Scalar\String_::class, ...self::MAGIC_CONSTANTS, Expr\ConstFetch::class,
        Expr\ClassConstFetch::class, Expr\PropertyFetch::class, Expr\NullsafePropertyFetch::class, Expr\Array_::class,
        Expr\ArrayDimFetch::class, Expr\UnaryMinus::class, Expr\UnaryPlus::class, Expr\BitwiseNot::class, Expr\BooleanNot::class,
        ...self::BINARY_OPERATORS, Expr\Ternary::class, Expr\New_::class,
    ];

    /** The conditions under which the syntax pass refuses a node, for the coverage of the differential test. */
    public const SYNTAX_REFUSALS = [
        'empty-dim', 'operator', 'static', 'prefixed-special', 'self-without-class', 'parent-without-parent', 'class-of-expression',
        'computed-name', 'new-in-member', 'new-class', 'argument-unpack', 'argument-placeholder', 'positional-after-named',
        'duplicate-named', 'by-reference', 'from-8-5', 'other', 'dropped-branch',
    ];

    /** The global constants an initializer reads, as the refusals list them. */
    public const SUPPORTED_CONSTANTS = 'true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_SIZE, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, PHP_FLOAT_DIG, NAN, INF, the M_* math constants, and PHP_EOL, DIRECTORY_SEPARATOR, PATH_SEPARATOR, PHP_OS_FAMILY and PHP_SHLIB_SUFFIX, which are proven for each system of contracts.platforms';

    private int $nodes = 0;

    /** @var array<string, int> production => times reached, for the coverage of the differential test */
    public static array $coverage = [];

    public function __construct(private readonly MemberSource $source)
    {
    }

    /**
     * @throws ConstantRefusal
     */
    public function evaluate(Expr $expr, EvaluationScope $scope, string $subject): mixed
    {
        $this->nodes = 0;

        return $this->value($expr, $scope, $subject);
    }

    private function value(Expr $expr, EvaluationScope $scope, string $subject): mixed
    {
        if (++$this->nodes > self::MAX_NODES) {
            throw PhpValues::budget($subject, 'an expression', self::MAX_NODES . ' nodes');
        }
        $production = $expr::class;
        self::$coverage[$production] = (self::$coverage[$production] ?? 0) + 1;

        return match (true) {
            $expr instanceof Scalar\Int_ => $expr->value,
            $expr instanceof Scalar\Float_ => PhpValues::floatLiteral($expr, $subject),
            $expr instanceof Scalar\String_ => $this->string($expr, $subject),
            $expr instanceof Expr\ConstFetch => $this->constant($expr, $scope, $subject),
            $expr instanceof Expr\ClassConstFetch => $this->classConstant($expr, $scope, $subject),
            $expr instanceof Expr\PropertyFetch => $this->property($expr, $scope, $subject),
            $expr instanceof Expr\Array_ => $this->array($expr, $scope, $subject),
            $expr instanceof Expr\ArrayDimFetch => $this->dim($expr, $scope, $subject),
            $expr instanceof Expr\UnaryMinus => PhpValues::unaryMinus($this->value($expr->expr, $scope, $subject), $subject),
            $expr instanceof Expr\UnaryPlus => PhpValues::unaryPlus($this->value($expr->expr, $scope, $subject), $subject),
            $expr instanceof Expr\BitwiseNot => PhpValues::bitwiseNot($this->value($expr->expr, $scope, $subject), $subject),
            $expr instanceof Expr\BooleanNot => !PhpValues::truthy($this->value($expr->expr, $scope, $subject), $subject),
            $expr instanceof BinaryOp\BooleanAnd, $expr instanceof BinaryOp\LogicalAnd => PhpValues::truthy($this->value($expr->left, $scope, $subject), $subject)
                && PhpValues::truthy($this->value($expr->right, $scope, $subject), $subject),
            $expr instanceof BinaryOp\BooleanOr, $expr instanceof BinaryOp\LogicalOr => PhpValues::truthy($this->value($expr->left, $scope, $subject), $subject)
                || PhpValues::truthy($this->value($expr->right, $scope, $subject), $subject),
            $expr instanceof BinaryOp\Coalesce => $this->coalesce($expr, $scope, $subject),
            $expr instanceof BinaryOp && in_array($expr::class, self::BINARY_OPERATORS, true) => PhpValues::binary(
                $expr->getOperatorSigil(),
                $this->value($expr->left, $scope, $subject),
                $this->value($expr->right, $scope, $subject),
                $subject,
            ),
            $expr instanceof Expr\Ternary => $this->ternary($expr, $scope, $subject),
            default => throw self::outside($subject, self::construct($expr)),
        };
    }

    private function string(Scalar\String_ $expr, string $subject): string
    {
        $raw = $expr->getAttribute('rawValue');
        if (!is_string($raw)) {
            throw PhpValues::unexpected($subject, 'the string literal has no source text');
        }
        $kind = $expr->getAttribute('kind');
        if ($kind === Scalar\String_::KIND_DOUBLE_QUOTED || $kind === Scalar\String_::KIND_HEREDOC) {
            $escape = PhpValues::invalidEscape($raw);
            if ($escape !== null) {
                throw self::invalidEscape($subject);
            }
            $octal = PhpValues::octalOverflow($raw);
            if ($octal !== null) {
                throw new ConstantRefusal(RefusalRule::OctalEscapeOverflow, sprintf(
                    '%s holds the escape %s, which is over \377: PHP warns when it compiles the file and keeps the low byte. Write \x%s instead.',
                    $subject,
                    $octal,
                    sprintf('%02x', octdec(substr($octal, 1)) & 0xFF),
                ));
            }
        }

        return $expr->value;
    }

    public static function invalidEscape(string $subject): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::InvalidEscape, sprintf(
            '%s holds the escape \u{...} without hex digits, which PHP rejects with a parse error for the whole file. Write the code point in hex, such as \u{1F600}.',
            $subject,
        ));
    }

    private function constant(Expr\ConstFetch $expr, EvaluationScope $scope, string $subject): mixed
    {
        $namespace = $scope->namespace;
        $keyword = GlobalNames::keyword($expr->name, $namespace);
        if ($keyword !== null) {
            return match ($keyword) {
                'true' => true,
                'false' => false,
                default => null,
            };
        }
        // The parse resolves names: a qualified, relative or imported name is fully qualified, and only an
        // unqualified name in a namespace stays as written, because PHP resolves it when the code runs.
        $resolved = GlobalNames::resolvedName($expr->name, $namespace);
        $global = GlobalNames::globalName($expr->name, $namespace);
        $candidate = GlobalNames::shadowCandidate($expr->name, $namespace);
        if ($global !== null && $candidate !== null && $this->source->hasNamespacedConstant($candidate)) {
            if (self::isReadable($global)) {
                throw new ConstantRefusal(RefusalRule::ShadowedConstant, sprintf('%s reads %s, which PHP reads instead of the built-in constant. Write \%s.', $subject, $candidate, $global));
            }
            throw self::globalConstant($subject, $candidate);
        }
        if ($this->source->hasUserConstant($resolved, $namespace)) {
            throw self::globalConstant($subject, $resolved);
        }
        if ($global !== null && array_key_exists($global, self::BUILTIN_CONSTANTS)) {
            return self::BUILTIN_CONSTANTS[$global];
        }
        if ($global !== null && array_key_exists($global, self::MATH_CONSTANTS)) {
            return self::mathConstant($global);
        }
        if ($global !== null && PlatformConstants::isModelled($global)) {
            // The value of the platform being proven: the result is kept for that platform only.
            self::$coverage['platform-constant'] = (self::$coverage['platform-constant'] ?? 0) + 1;

            return $this->source->platformConstant($global);
        }
        $family = $global === null ? null : PlatformConstants::family($global);
        if ($global !== null && $family !== null) {
            $instruction = $family === 'os'
                ? "Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."
                : 'Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.';
            throw new ConstantRefusal(RefusalRule::BuiltinConstant, $family === 'os'
                ? sprintf('%s reads %s, the name of the system PHP was compiled on, which is not always the system the code runs on. %s', $subject, $global, $instruction)
                : sprintf('%s reads %s, which %s %s', $subject, $global, PlatformConstants::reason($family), $instruction));
        }
        $last = GlobalNames::builtinLast($expr->name, $namespace);
        if ($last !== null) {
            $lastFamily = PlatformConstants::family($last);
            $instruction = $lastFamily === 'os'
                ? "Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."
                : 'Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.';
            $advice = match (true) {
                // PHP reads the unqualified keyword as the value in every namespace, so it needs no backslash.
                in_array($last, ['true', 'false', 'null'], true) => sprintf('Write %s to read the built-in constant.', $last),
                self::isReadable($last) => sprintf('Write \%s to read the built-in constant.', $last),
                // The built-in constant itself is refused too, for the reason of its family.
                default => sprintf('Writing \%s would read the built-in constant, which is refused too: it %s %s', $last, PlatformConstants::reason((string) $lastFamily), $instruction),
            };
            throw new ConstantRefusal(RefusalRule::BuiltinConstant, sprintf(
                '%s reads the constant %s, which is not the built-in constant %s: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. %s',
                $subject,
                $resolved,
                $last,
                $advice,
            ));
        }
        if (!$this->source->hasNamespacedConstant($resolved)) {
            throw new ConstantRefusal(RefusalRule::BuiltinConstant, sprintf(
                '%s reads the constant %s, but no constant of that name is known. Fix the name: constant names are case-sensitive, except true, false and null.',
                $subject,
                $resolved,
            ));
        }

        throw new ConstantRefusal(RefusalRule::BuiltinConstant, sprintf(
            '%s reads the constant %s, which is not part of the verified subset (supported: %s). Its value can differ between PHP versions, systems or installations. Read it where the code runs and pass it in as a parameter, or compare with the constant outside the verified method.',
            $subject,
            $resolved,
            self::SUPPORTED_CONSTANTS,
        ));
    }

    /**
     * Whether an initializer reads the global constant of that name: a fixed built-in constant, a math
     * constant, or a constant modelled per platform.
     */
    private static function isReadable(string $global): bool
    {
        return array_key_exists($global, self::BUILTIN_CONSTANTS) || array_key_exists($global, self::MATH_CONSTANTS) || PlatformConstants::isModelled($global);
    }

    public static function mathConstant(string $name): float
    {
        $unpacked = unpack('E', (string) hex2bin(self::MATH_CONSTANTS[$name]));

        return is_array($unpacked) && is_float($unpacked[1]) ? $unpacked[1] : NAN;
    }

    private static function globalConstant(string $subject, string $name): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::GlobalConstant, sprintf(
            '%s reads the global constant %s, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.',
            $subject,
            $name,
        ));
    }

    private function classConstant(Expr\ClassConstFetch $expr, EvaluationScope $scope, string $subject): mixed
    {
        if (!$expr->class instanceof Name || !$expr->name instanceof Node\Identifier) {
            throw self::outside($subject, 'a dynamic class constant fetch');
        }
        $special = self::specialName($expr->class);
        if ($special !== null && $special[1]) {
            throw self::outside($subject, 'the class name ' . self::written($expr->class));
        }
        $class = $expr->class->toLowerString();
        if ($scope->traitOwn && in_array($class, ['self', 'parent', 'static'], true)) {
            throw new ConstantRefusal(RefusalRule::TraitScope, sprintf('%s uses %s:: in a trait, which PHP resolves only in each class that uses the trait. Declare the constant in each class that uses the trait instead.', $subject, $class));
        }
        if ($expr->name->toLowerString() === 'class') {
            throw new ConstantRefusal(RefusalRule::ClassName, sprintf(
                "%s reads %s::class, which is not part of the verified subset. Write the class name as a string literal, such as 'App\\Unit'.",
                $subject,
                $expr->class->toString(),
            ));
        }
        if ($class === 'static') {
            throw self::outside($subject, 'static::');
        }

        return $this->source->fetch($scope, $expr, $subject);
    }

    private function property(Expr\PropertyFetch $expr, EvaluationScope $scope, string $subject): mixed
    {
        $object = $this->value($expr->var, $scope, $subject);
        if (!$object instanceof EnumCaseValue || !$expr->name instanceof Node\Identifier) {
            throw self::outside($subject, '->');
        }
        $name = $expr->name->toString();
        if ($name === 'name') {
            return $object->case;
        }
        if ($name === 'value') {
            return $this->source->caseValue($object, $subject);
        }

        throw self::outside($subject, '->' . $name);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function array(Expr\Array_ $expr, EvaluationScope $scope, string $subject): array
    {
        $array = [];
        foreach ($expr->items as $item) {
            if ($item->byRef) {
                throw self::outside($subject, 'a reference');
            }
            if ($item->unpack) {
                $spread = $this->value($item->value, $scope, $subject);
                if (!is_array($spread)) {
                    throw self::spreadOperand($subject, $spread);
                }
                foreach ($spread as $key => $element) {
                    $array = is_int($key) ? PhpValues::append($array, $element, $subject) : PhpValues::set($array, $key, $element, $subject);
                }
                continue;
            }
            if ($item->key === null) {
                $array = PhpValues::append($array, $this->value($item->value, $scope, $subject), $subject);
                continue;
            }
            $key = PhpValues::key($this->value($item->key, $scope, $subject), $subject);
            $array = PhpValues::set($array, $key, $this->value($item->value, $scope, $subject), $subject);
        }

        return $array;
    }

    public static function spreadOperand(string $subject, mixed $spread): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::SpreadOperand, sprintf(
            '%s spreads %s: PHP stops with "Only arrays and Traversables can be unpacked", for the whole file when it computes the value while compiling. Spread an array.',
            $subject,
            PhpValues::noun($spread),
        ));
    }

    private function dim(Expr\ArrayDimFetch $expr, EvaluationScope $scope, string $subject): mixed
    {
        if ($expr->dim === null) {
            throw self::outside($subject, '[]');
        }
        $container = $this->value($expr->var, $scope, $subject);
        $key = $this->value($expr->dim, $scope, $subject);
        if (is_string($container)) {
            throw new ConstantRefusal(RefusalRule::StringOffset, sprintf('%s reads an offset of a string, which is not part of the verified subset. Write the character as a string literal.', $subject));
        }
        if (!is_array($container)) {
            throw new ConstantRefusal(RefusalRule::OperandType, sprintf('%s reads a key of %s, which is not part of the verified subset. Read a key of an array.', $subject, PhpValues::noun($container)));
        }
        $key = PhpValues::key($key, $subject, true);
        if (!array_key_exists($key, $container)) {
            throw new ConstantRefusal(RefusalRule::MissingKey, sprintf(
                '%s reads the key %s of an array that does not have it: PHP raises the warning "Undefined array key" and uses null. Fix the key, or write ?? and a default.',
                $subject,
                PhpValues::describe($key),
            ));
        }

        return $container[$key];
    }

    private function coalesce(BinaryOp\Coalesce $expr, EvaluationScope $scope, string $subject): mixed
    {
        if ($expr->left instanceof Expr\ArrayDimFetch) {
            self::$coverage['isset-dim'] = (self::$coverage['isset-dim'] ?? 0) + 1;
        }
        $left = $expr->left instanceof Expr\ArrayDimFetch ? $this->quietDim($expr->left, $scope, $subject) : $this->value($expr->left, $scope, $subject);

        return $left ?? $this->value($expr->right, $scope, $subject);
    }

    /**
     * A chain of dims under `??`, read in isset mode: a missing key, or a key of a missing element, is null.
     */
    private function quietDim(Expr\ArrayDimFetch $expr, EvaluationScope $scope, string $subject): mixed
    {
        if ($expr->dim === null) {
            throw self::outside($subject, '[]');
        }
        $missing = false;
        if ($expr->var instanceof Expr\ArrayDimFetch) {
            $container = $this->quietDim($expr->var, $scope, $subject);
            $missing = $container === null;
        } else {
            $container = $this->value($expr->var, $scope, $subject);
        }
        $key = $this->value($expr->dim, $scope, $subject);
        if ($key === null || $key instanceof EnumCaseValue || is_array($key)) {
            // In isset mode PHP reads these keys without the diagnostic of a plain read.
            throw new ConstantRefusal(RefusalRule::OperandType, sprintf('%s reads the key %s under ??, which is not part of the verified subset. Use an int or a string key.', $subject, PhpValues::describe($key)));
        }
        $key = PhpValues::key($key, $subject, true);
        if ($missing) {
            return null;
        }
        if (!is_array($container)) {
            throw new ConstantRefusal(RefusalRule::OperandType, sprintf('%s reads a key of %s under ??, which is not part of the verified subset. Read a key of an array.', $subject, PhpValues::noun($container)));
        }

        return $container[$key] ?? null;
    }

    private function ternary(Expr\Ternary $expr, EvaluationScope $scope, string $subject): mixed
    {
        if ($expr->if === null) {
            self::$coverage['short-ternary'] = (self::$coverage['short-ternary'] ?? 0) + 1;
        }
        $condition = $this->value($expr->cond, $scope, $subject);
        if (PhpValues::truthy($condition, $subject)) {
            return $expr->if === null ? $condition : $this->value($expr->if, $scope, $subject);
        }

        return $this->value($expr->else, $scope, $subject);
    }

    public static function outside(string $subject, string $construct): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::OutsideGrammar, sprintf(
            '%s uses %s, which the extension cannot evaluate. Write the value as a literal, or with the operators listed in Class constants.',
            $subject,
            $construct,
        ));
    }

    public static function construct(Node $node): string
    {
        return match (true) {
            $node instanceof Scalar\MagicConst => $node->getName(),
            $node instanceof Expr\Cast => 'a cast',
            $node instanceof Expr\Closure, $node instanceof Expr\ArrowFunction => 'a closure',
            $node instanceof Expr\New_ => 'new',
            $node instanceof Expr\NullsafePropertyFetch => '?->',
            $node instanceof Expr\Variable => 'a variable',
            $node instanceof Expr\FuncCall => $node->name instanceof Name ? sprintf('a call to %s()', $node->name->toString()) : 'a call',
            $node instanceof Expr\Match_ => 'match',
            $node instanceof Scalar\InterpolatedString => 'an interpolated string',
            default => 'the expression ' . (new \ReflectionClass($node))->getShortName(),
        };
    }

    /**
     * The first node of an initializer that PHP does not accept in a constant expression of that
     * context on every supported version, as a refusal; null when every node is accepted.
     *
     * This is an allow-list: a node is accepted only when its exact class is one of
     * {@see SYNTAX_PRODUCTIONS} and the condition this method checks for that class holds. Every other
     * node is refused, so a construct PHP's compiler rejects cannot pass because its class looks like an
     * accepted one (a read with an empty dim, the pipe operator, `parent::class` without a parent).
     *
     * @param bool $newAllowed `new` is valid in parameter defaults, attribute arguments, static variables and global constants
     * @param CompileScope $scope the class scope PHP compiles the expression in
     */
    public static function unsupportedNode(Expr $expr, bool $newAllowed, string $subject, CompileScope $scope): ?ConstantRefusal
    {
        $found = null;
        // A construct PHP rejects while it compiles the file, unless it is in a branch PHP drops (see $visit).
        $refuse = static function (string $condition, string $construct, string $instruction, bool $dropped) use (&$found, $subject): void {
            self::$coverage['syntax-refused:' . $condition] = (self::$coverage['syntax-refused:' . $condition] ?? 0) + 1;
            if ($dropped) {
                self::$coverage['syntax-refused:dropped-branch'] = (self::$coverage['syntax-refused:dropped-branch'] ?? 0) + 1;
            }
            $found = new ConstantRefusal(RefusalRule::InvalidConstantExpression, sprintf(
                $dropped
                    ? '%s uses %s, which PHP does not accept in a constant expression, in a branch of a ternary, ?: or ??: PHP drops that branch while it compiles the file when it can compute the condition, and stops the whole file otherwise, which the extension does not model. %s'
                    : '%s uses %s, which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. %s',
                $subject,
                $construct,
                $instruction,
            ), overApproximated: $dropped);
        };
        // A construct PHP accepts or rejects depending on what it can compute while compiling, which the extension does not model.
        $unmodelled = static function (string $condition, string $construct, string $instruction) use (&$found, $subject): void {
            self::$coverage['syntax-refused:' . $condition] = (self::$coverage['syntax-refused:' . $condition] ?? 0) + 1;
            $found = new ConstantRefusal(RefusalRule::InvalidConstantExpression, sprintf(
                '%s uses %s, which PHP accepts in a constant expression only when it can compute part of it while compiling, and the extension does not model when it can, so PHP may stop the whole file. %s',
                $subject,
                $construct,
                $instruction,
            ), overApproximated: true);
        };
        // $dropped: the node is in a branch of a ternary, of ?: or of ?? that PHP drops while it compiles when
        // it can compute the condition (zend_eval_const_expr() folds the condition first and compiles only the
        // branch it takes), so a construct it rejects there stops the file only when it cannot; && and || keep
        // both sides.
        $visit = static function (Node $node, bool $dropped) use (&$visit, &$found, $refuse, $unmodelled, $newAllowed, $subject, $scope): void {
            if ($found !== null) {
                return;
            }
            if ($node instanceof Expr\Cast || ($node instanceof Expr\Closure && $node->static && $node->uses === []) || self::firstClassCallable($node)) {
                self::$coverage['syntax-refused:from-8-5'] = (self::$coverage['syntax-refused:from-8-5'] ?? 0) + 1;
                if ($dropped) {
                    self::$coverage['syntax-refused:dropped-branch'] = (self::$coverage['syntax-refused:dropped-branch'] ?? 0) + 1;
                }
                $found = new ConstantRefusal(RefusalRule::ConstantExpressionFrom85, sprintf(
                    $dropped
                        ? '%s uses %s, which PHP 8.3 and 8.4 do not accept in a constant expression, in a branch of a ternary, ?: or ??: they drop that branch while they compile the file when they can compute the condition, and stop the whole file otherwise, which the extension does not model. Write the value as a literal.'
                        : '%s uses %s, which PHP accepts in a constant expression only from PHP 8.5, so PHP 8.3 and 8.4 stop the whole file when they compile it. Write the value as a literal.',
                    $subject,
                    self::construct($node),
                ), overApproximated: $dropped);

                return;
            }
            if (!in_array($node::class, self::SYNTAX_PRODUCTIONS, true)) {
                if ($node instanceof BinaryOp) {
                    $refuse('operator', 'the operator ' . $node->getOperatorSigil(), 'Write the value with the operators listed in Class constants.', $dropped);
                } else {
                    $refuse('other', self::construct($node), 'Write the value as a literal.', $dropped);
                }

                return;
            }
            $children = [];
            $branches = [];
            if ($node instanceof Expr\ClassConstFetch) {
                $isClass = $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'class';
                if (!$node->class instanceof Name) {
                    if ($isClass) {
                        $refuse('class-of-expression', '::class on an expression', 'Write the class name.', $dropped);
                    } else {
                        $unmodelled('class-of-expression', 'a constant of a class given by an expression', 'Write the class name.');
                    }

                    return;
                }
                $special = self::specialName($node->class);
                if ($special !== null && $special[0] === 'static') {
                    $refuse('static', self::written($node->class) . '::', 'Use self:: instead.', $dropped);

                    return;
                }
                if ($isClass) {
                    // PHP reads `\self::class` and `namespace\parent::class` as `self::class` and `parent::class`.
                    if ($special !== null && $special[0] === 'self' && $scope === CompileScope::NoClass) {
                        $refuse('self-without-class', 'self::class outside a class', 'Write the class name.', $dropped);

                        return;
                    }
                    if ($special !== null && $special[0] === 'parent' && ($scope === CompileScope::NoClass || $scope === CompileScope::ClassWithoutParent)) {
                        $refuse('parent-without-parent', 'parent::class where there is no parent class', 'Write the class name.', $dropped);

                        return;
                    }
                } elseif ($special !== null && $special[1]) {
                    $refuse('prefixed-special', 'the class name ' . self::written($node->class), 'Write self:: or parent:: without a namespace.', $dropped);

                    return;
                } elseif (!$node->name instanceof Node\Identifier) {
                    $unmodelled('computed-name', 'a class constant with a computed name', 'Write the name of the constant.');

                    return;
                }
            } elseif ($node instanceof Expr\New_) {
                if (!$newAllowed) {
                    $refuse('new-in-member', 'new', 'Create the object in a method instead.', $dropped);

                    return;
                }
                if ($node->class instanceof Node\Stmt\Class_) {
                    $refuse('new-class', 'new with an anonymous class', 'Declare the class and create it by its name.', $dropped);

                    return;
                }
                if (!$node->class instanceof Name) {
                    $unmodelled('new-class', 'new with a computed class name', 'Write the class name.');

                    return;
                }
                $special = self::specialName($node->class);
                if ($special !== null && ($special[0] === 'static' || $special[1])) {
                    $refuse('new-class', 'new ' . self::written($node->class), 'Write self, parent or the class name.', $dropped);

                    return;
                }
                $found = self::unsupportedArguments($node->args, false, $subject, $dropped);
                if ($found !== null) {
                    return;
                }
                foreach ($node->args as $arg) {
                    if ($arg instanceof Node\Arg) {
                        $children[] = $arg->value;
                    }
                }
            } elseif ($node instanceof Expr\Array_) {
                foreach ($node->items as $item) {
                    if ($item->byRef) {
                        $refuse('by-reference', 'an array element taken by reference', 'Remove the &.', $dropped);

                        return;
                    }
                    if ($item->key !== null) {
                        $children[] = $item->key;
                    }
                    $children[] = $item->value;
                }
            } elseif ($node instanceof Expr\ArrayDimFetch) {
                if ($node->dim === null) {
                    $refuse('empty-dim', '[] to read an element', 'Write the key of the element.', $dropped);

                    return;
                }
                $children = [$node->var, $node->dim];
            } elseif ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) {
                if (!$node->name instanceof Node\Identifier) {
                    $unmodelled('computed-name', 'a property with a computed name', 'Write ->name or ->value.');

                    return;
                }
                $children = [$node->var];
            } elseif ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus || $node instanceof Expr\BitwiseNot || $node instanceof Expr\BooleanNot) {
                $children = [$node->expr];
            } elseif ($node instanceof BinaryOp\Coalesce) {
                $children = [$node->left];
                $branches = [$node->right];
            } elseif ($node instanceof BinaryOp) {
                $children = [$node->left, $node->right];
            } elseif ($node instanceof Expr\Ternary) {
                $children = [$node->cond];
                $branches = $node->if === null ? [$node->else] : [$node->if, $node->else];
            }
            // Scalars, magic constants and constant fetches have no part left to check.
            self::$coverage['syntax:' . $node::class] = (self::$coverage['syntax:' . $node::class] ?? 0) + 1;
            foreach ($children as $child) {
                $visit($child, $dropped);
            }
            foreach ($branches as $branch) {
                $visit($branch, true);
            }
        };
        $visit($expr, false);

        return $found;
    }

    /**
     * The first argument of an attribute or of a `new` in a constant expression that PHP's compiler
     * rejects, as a refusal; null when the argument list is accepted.
     *
     * @param array<Node> $args
     * @param bool $dropped the `new` is in a branch that PHP drops when it can compute the condition
     */
    public static function unsupportedArguments(array $args, bool $attribute, string $subject, bool $dropped = false): ?ConstantRefusal
    {
        $found = null;
        $refuse = static function (string $condition, string $construct, string $instruction) use (&$found, $subject, $dropped): void {
            self::$coverage['syntax-refused:' . $condition] = (self::$coverage['syntax-refused:' . $condition] ?? 0) + 1;
            if ($dropped) {
                self::$coverage['syntax-refused:dropped-branch'] = (self::$coverage['syntax-refused:dropped-branch'] ?? 0) + 1;
            }
            $found = new ConstantRefusal(RefusalRule::InvalidConstantExpression, sprintf(
                $dropped
                    ? '%s uses %s, which PHP does not accept in a constant expression, in a branch of a ternary, ?: or ??: PHP drops that branch while it compiles the file when it can compute the condition, and stops the whole file otherwise, which the extension does not model. %s'
                    : '%s uses %s, which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. %s',
                $subject,
                $construct,
                $instruction,
            ), overApproximated: $dropped);
        };
        $named = [];
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg) {
                $refuse('argument-placeholder', 'a placeholder among the arguments', 'Write the arguments.');

                break;
            }
            if ($arg->unpack) {
                $refuse('argument-unpack', 'an argument unpacked with ...', 'Write each argument.');

                break;
            }
            if ($arg->byRef) {
                $refuse('by-reference', 'an argument passed by reference', 'Remove the &.');

                break;
            }
            if ($arg->name === null) {
                if ($named !== []) {
                    $refuse('positional-after-named', 'a positional argument after a named one', 'Move the positional arguments first.');

                    break;
                }
                continue;
            }
            $name = $arg->name->toString();
            // PHP checks the names of the arguments of a `new` only when it creates the object.
            if ($attribute && isset($named[$name])) {
                $refuse('duplicate-named', 'the named argument ' . $name . ' twice', 'Name each argument once.');

                break;
            }
            $named[$name] = true;
        }

        return $found;
    }

    /**
     * `self`, `parent` or `static` (lower-cased) when the class name is one of them as written, with
     * whether it is written with a leading `\` or `namespace\`, which PHP rejects except before `::class`.
     *
     * @return array{string, bool}|null
     */
    private static function specialName(Name $name): ?array
    {
        $written = $name->getAttribute('originalName');
        $written = $written instanceof Name ? $written : $name;
        // A name of several segments is lower-cased with its separators, so it is none of the three.
        $lower = $written->toLowerString();
        if (!in_array($lower, ['self', 'parent', 'static'], true)) {
            return null;
        }

        return [$lower, GlobalNames::misqualifiedSpecialClass($written)];
    }

    private static function written(Name $name): string
    {
        $written = $name->getAttribute('originalName');

        return ($written instanceof Name ? $written : $name)->toCodeString();
    }

    private static function firstClassCallable(Node $node): bool
    {
        return ($node instanceof Expr\FuncCall || $node instanceof Expr\StaticCall) && $node->isFirstClassCallable();
    }
}

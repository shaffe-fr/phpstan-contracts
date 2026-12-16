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

    public const SUPPORTED_CONSTANTS = 'true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_SIZE, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, PHP_FLOAT_DIG, NAN, INF and the M_* math constants of PHP';

    /** Built-in constants whose value depends on the platform or the PHP build that runs the code. */
    private const PLATFORM_CONSTANTS = ['PHP_EOL', 'DIRECTORY_SEPARATOR', 'PATH_SEPARATOR', 'PHP_OS', 'PHP_OS_FAMILY', 'PHP_VERSION', 'PHP_MAJOR_VERSION', 'PHP_MINOR_VERSION', 'PHP_RELEASE_VERSION', 'PHP_VERSION_ID', 'PHP_EXTRA_VERSION', 'PHP_SAPI', 'PHP_BINARY', 'PHP_MAXPATHLEN', 'PHP_DEBUG', 'PHP_ZTS', 'PHP_SHLIB_SUFFIX', 'PHP_FD_SETSIZE'];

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
            $expr instanceof BinaryOp => PhpValues::binary(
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
        $lower = $expr->name->toLowerString();
        $unqualified = ltrim($lower, '\\');
        if (in_array($unqualified, ['true', 'false', 'null'], true)) {
            return match ($unqualified) {
                'true' => true,
                'false' => false,
                default => null,
            };
        }
        // The parse resolves names: a qualified, relative or imported name is fully qualified, and only an
        // unqualified name in a namespace stays as written, because PHP resolves it when the code runs.
        $resolved = ltrim($expr->name->toString(), '\\');
        $global = self::globalName($expr->name);
        if ($global !== null && !$expr->name->isFullyQualified() && $scope->namespace !== null && $scope->namespace !== '' && $this->source->hasNamespacedConstant($scope->namespace . '\\' . $global)) {
            if (self::isBuiltinName($global)) {
                throw new ConstantRefusal(RefusalRule::ShadowedConstant, sprintf('%s reads %s\%s, which PHP reads instead of the built-in constant. Write \%s.', $subject, $scope->namespace, $global, $global));
            }
            throw self::globalConstant($subject, $scope->namespace . '\\' . $global);
        }
        if ($this->source->hasUserConstant($resolved, $scope->namespace)) {
            throw self::globalConstant($subject, $resolved);
        }
        if ($global !== null && array_key_exists($global, self::BUILTIN_CONSTANTS)) {
            return self::BUILTIN_CONSTANTS[$global];
        }
        if ($global !== null && array_key_exists($global, self::MATH_CONSTANTS)) {
            return self::mathConstant($global);
        }
        $last = $expr->name->getLast();
        if ($global === null && self::isBuiltinName($last)) {
            throw new ConstantRefusal(RefusalRule::BuiltinConstant, sprintf(
                '%s reads the constant %s, which is not the built-in constant %s: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \%s to read the built-in constant.',
                $subject,
                $resolved,
                $last,
                $last,
            ));
        }

        if ($global !== null && in_array($global, self::PLATFORM_CONSTANTS, true)) {
            throw new ConstantRefusal(RefusalRule::BuiltinConstant, sprintf(
                '%s reads the constant %s, whose value depends on the platform or the PHP build that runs the code; how the extension models such values is still being designed (supported now: %s). Write its value as a literal.',
                $subject,
                $resolved,
                self::SUPPORTED_CONSTANTS,
            ));
        }

        throw new ConstantRefusal(RefusalRule::BuiltinConstant, sprintf(
            '%s reads the constant %s, which is not part of the verified subset (supported: %s). Write its value as a literal.',
            $subject,
            $resolved,
            self::SUPPORTED_CONSTANTS,
        ));
    }

    /**
     * The name of the global constant PHP may read for that name: a fully qualified name of one segment,
     * or an unqualified name (read in the namespace first, then globally). Null for every other name, which
     * PHP reads in its namespace only.
     */
    private static function globalName(Name $name): ?string
    {
        if ($name instanceof Name\Relative) {
            return null;
        }

        return count($name->getParts()) === 1 ? $name->getFirst() : null;
    }

    private static function isBuiltinName(string $name): bool
    {
        return array_key_exists($name, self::BUILTIN_CONSTANTS) || array_key_exists($name, self::MATH_CONSTANTS);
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
     * @param bool $newAllowed `new` is valid in parameter defaults, attribute arguments, static variables and global constants
     */
    public static function unsupportedNode(Expr $expr, bool $newAllowed, string $subject): ?ConstantRefusal
    {
        $found = null;
        $visit = static function (Node $node) use (&$visit, &$found, $newAllowed, $subject): void {
            if ($found !== null) {
                return;
            }
            if ($node instanceof Expr\Cast || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                $found = new ConstantRefusal(RefusalRule::ConstantExpressionFrom85, sprintf(
                    '%s uses %s, which PHP accepts in a constant expression only from PHP 8.5, so PHP 8.3 and 8.4 stop the whole file when they compile it. Write the value as a literal.',
                    $subject,
                    self::construct($node),
                ));

                return;
            }
            $accepted = $node instanceof Scalar\Int_ || $node instanceof Scalar\Float_ || $node instanceof Scalar\String_
                || $node instanceof Scalar\MagicConst || $node instanceof Expr\ConstFetch || $node instanceof Expr\Array_
                || $node instanceof Node\ArrayItem || $node instanceof Expr\ArrayDimFetch || $node instanceof Expr\UnaryMinus
                || $node instanceof Expr\UnaryPlus || $node instanceof Expr\BitwiseNot || $node instanceof Expr\BooleanNot
                || $node instanceof BinaryOp || $node instanceof Expr\Ternary || $node instanceof Name || $node instanceof Node\Identifier
                || $node instanceof Node\Arg
                || (($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) && $node->name instanceof Node\Identifier)
                || ($node instanceof Expr\ClassConstFetch && $node->class instanceof Name && $node->class->toLowerString() !== 'static' && $node->name instanceof Node\Identifier)
                || ($newAllowed && $node instanceof Expr\New_ && $node->class instanceof Name);
            if (!$accepted) {
                $what = match (true) {
                    $node instanceof Expr\New_ => ['new', 'Create the object in a method instead.'],
                    $node instanceof Expr\ClassConstFetch => ['static::', 'Use self:: instead.'],
                    default => [self::construct($node), 'Write the value as a literal.'],
                };
                $found = new ConstantRefusal(RefusalRule::InvalidConstantExpression, sprintf(
                    '%s uses %s, which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. %s',
                    $subject,
                    $what[0],
                    $what[1],
                ));

                return;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->$name;
                foreach (is_array($child) ? $child : [$child] as $inner) {
                    if ($inner instanceof Node) {
                        $visit($inner);
                    }
                }
            }
        };
        $visit($expr);

        return $found;
    }
}

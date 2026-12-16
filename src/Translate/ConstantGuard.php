<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionEnum;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionEnumBackedCase;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ConstantReflection;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;

/**
 * Why a class constant or an enum case cannot be read as the value PHPStan folds it to.
 *
 * Some initializers make the folded value wrong for some runs: reading a
 * `#[\Deprecated]` constant, case or global constant, or converting a float to an int
 * implicitly (`1.5 | 0`), runs the error handler (and throws under the handlers of
 * Laravel or PHPUnit), and converting
 * a float to a string depends on the `precision` ini setting, which PHPStan folds with
 * its own value. That conversion is a concatenation, a `(string)` cast, or an ordering
 * (`<`, `<=`, `>`, `>=`, `<=>`) between a float and a string. Constants referenced by the
 * initializer are checked the same way, and one declared float that holds an int is refused
 * there, because PHPStan folds the initializer with the int where PHP reads a float.
 *
 * A global constant that is not built in is evaluated where it is defined, not where it
 * is read, so only the float-to-string conversion is looked for in its initializer: what
 * runs the error handler there runs it where the constant is defined.
 */
final class ConstantGuard
{
    /** @var array<string, array{Expr|string, Dependencies}> global constant => its initializer with every name resolved, or why it cannot be found, and what finding it read */
    private array $globalInitializers = [];

    /** @var array{string|null}|null while {@see foldedReads()} runs: why a constant it reached cannot be followed */
    private ?array $unfollowed = null;

    public function __construct(
        private readonly Lookups $lookups,
        private readonly InitializerExprTypeResolver $initializers,
        private readonly SourceFiles $sources,
    ) {
    }

    /**
     * By attribute name rather than isDeprecated(), which also counts the `@deprecated`
     * PHPDoc tag, and so that the verdict does not depend on the PHP version running
     * PHPStan: the attribute has an effect from PHP 8.4 on.
     *
     * @param list<AttributeReflection> $attributes
     */
    public static function hasDeprecatedAttribute(array $attributes): bool
    {
        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->getName(), '\\'), 'Deprecated') === 0) {
                return true;
            }
        }

        return false;
    }

    public function constantRefusal(ClassConstantReflection $constant): ?string
    {
        $seen = [];

        return $this->constant($constant, $seen, true);
    }

    public function caseRefusal(ClassReflection $enum, string $case, bool $wholeEnum = true): ?string
    {
        $seen = [];

        return $this->enumCase($enum, $case, $seen, true) ?? ($wholeEnum ? $this->enumRefusal($enum) : null);
    }

    /**
     * The first class constant fetched from a backed enum, and from()/tryFrom(), make PHP evaluate every
     * case and every constant of the enum (its own, and those of its interfaces and traits). One that reads
     * a misfolded table or a deprecated constant fails or reports there, whichever one the method reads.
     */
    public function enumRefusal(ClassReflection $enum): ?string
    {
        $native = $enum->getNativeReflection();
        if (!$enum->isBackedEnum() || !$native instanceof ReflectionEnum) {
            return null;
        }
        $backing = $enum->getBackedEnumType();
        $values = [];
        foreach ($native->getReflectionConstants() as $member) {
            if ($member->isEnumCase()) {
                $case = $native->getCase($member->getName());
                if (!$case instanceof ReflectionEnumBackedCase) {
                    continue;
                }
                $refusal = $this->initializerRefusal($case->getValueExpression(), $enum)
                    ?? $this->backingTableRefusal($case->getValueExpression(), $enum)
                    ?? $this->unfoldedRefusal($case->getValueExpression(), $enum)
                    ?? $this->backingValueRefusal($case->getValueExpression(), $enum, $backing, $member->getName(), $values);
                $what = 'case ' . $member->getName();
            } else {
                if (!$enum->hasConstant($member->getName())) {
                    continue;
                }
                $constant = $enum->getConstant($member->getName());
                $owner = $constant->getDeclaringClass();
                $refusal = $this->initializerRefusal($constant->getValueExpr(), $owner)
                    ?? $this->backingTableRefusal($constant->getValueExpr(), $owner)
                    ?? $this->unfoldedRefusal($constant->getValueExpr(), $owner)
                    ?? $this->typedRefusal($constant);
                $what = 'constant ' . $member->getName();
            }
            if ($refusal !== null) {
                return sprintf('Enum %s evaluates all its cases and constants when one is read, and its %s is refused: %s', $enum->getDisplayName(), $what, $refusal);
            }
        }

        return null;
    }

    /**
     * An initializer PHPStan folds to mixed or never, or to an array holding one, fails in PHP (missing key,
     * modulo by zero, ...): a direct read of it is refused, and so is the evaluation of a sibling member.
     */
    private function unfoldedRefusal(Expr $initializer, ClassReflection $context): ?string
    {
        $type = $this->initializers->getType($initializer, InitializerExprContext::fromClassReflection($context));
        $failing = false;
        TypeTraverser::map($type, static function (Type $inner, callable $traverse) use (&$failing): Type {
            if ($inner instanceof MixedType || $inner instanceof NeverType) {
                $failing = true;

                return $inner;
            }

            return $traverse($inner);
        });
        if ($failing) {
            return sprintf('PHPStan cannot compute its initializer (it folds to %s), and PHP fails or runs the error handler when it evaluates it. Fix the initializer, or move the constant out of the enum.', $type->describe(VerbosityLevel::typeOnly()));
        }

        return null;
    }

    /**
     * A constant with a native type throws a TypeError when its value does not fit that type, where PHPStan folds the
     * initializer without checking it. An int is accepted by float, as in PHP.
     */
    private function typedRefusal(ClassConstantReflection $constant): ?string
    {
        $native = $constant->getNativeType();
        if (!$constant->hasNativeType() || $native === null) {
            return null;
        }
        $owner = $constant->getDeclaringClass();
        $folded = $this->initializers->getType($constant->getValueExpr(), InitializerExprContext::fromClassReflection($owner));
        if ($native->accepts($folded, true)->yes()) {
            return null;
        }

        return sprintf(
            'Constant %s::%s is declared %s but its initializer folds to %s, so PHP throws a TypeError when it evaluates it. Fix the declared type or the value.',
            $owner->getDisplayName(),
            $constant->getName(),
            $native->describe(VerbosityLevel::typeOnly()),
            $folded->describe(VerbosityLevel::value()),
        );
    }

    /**
     * PHP throws a TypeError when a case value is not of the backing type, and an Error when two cases share a value.
     *
     * @param array<string, string> $values folded value => the case that has it
     */
    private function backingValueRefusal(Expr $initializer, ClassReflection $context, ?Type $backing, string $case, array &$values): ?string
    {
        $type = $this->initializers->getType($initializer, InitializerExprContext::fromClassReflection($context));
        if ($backing !== null && !$backing->isSuperTypeOf($type)->yes()) {
            return sprintf('its value is %s, but the enum is backed by %s, so PHP throws a TypeError when it evaluates the enum. Fix the value or the backing type.', $type->describe(VerbosityLevel::value()), $backing->describe(VerbosityLevel::typeOnly()));
        }
        $scalars = $type->getConstantScalarValues();
        if (count($scalars) !== 1) {
            return null;
        }
        $key = get_debug_type($scalars[0]) . ':' . var_export($scalars[0], true);
        if (isset($values[$key])) {
            return sprintf('it has the same value as case %s, so PHP throws an Error when it evaluates the enum. Give each case its own value.', $values[$key]);
        }
        $values[$key] = $case;

        return null;
    }

    /**
     * Why the array PHPStan folds a constant to may not be the array PHP builds, so that a table cannot be read from it.
     *
     * PHPStan numbers an automatic key after a negative one from 0 where PHP 8.3 numbers it from the key
     * after it, puts the keys of the right operand of `+` first, and folds an automatic key past
     * PHP_INT_MAX in a spread to optional keys. The first two are looked for in the
     * initializer and in the constants it reads; the last one is left to the folded type.
     */
    public function tableRefusal(ClassConstantReflection $constant): ?string
    {
        $seen = [];
        return $this->tableConstant($constant, $seen);
    }

    /**
     * For the backing value of an enum case, which can read a table as a constant does.
     */
    public function backingTableRefusal(Expr $initializer, ClassReflection $context): ?string
    {
        $seen = [];

        return $this->tableInitializer($initializer, InitializerExprContext::fromClassReflection($context), $context, 'An initializer in ' . $context->getDisplayName(), $seen);
    }

    /**
     * For the backing value of an enum case, whose deprecation is checked where the case is read.
     */
    public function initializerRefusal(Expr $initializer, ClassReflection $context): ?string
    {
        $seen = [];

        return $this->walk($initializer, InitializerExprContext::fromClassReflection($context), $context, 'An initializer in ' . $context->getDisplayName(), $seen, true);
    }

    /**
     * Records what PHPStan reads when it folds a constant or an enum case into a PHPDoc
     * type: the program never evaluates it there, so nothing about its value is refused,
     * but the files the value comes from decide the type.
     *
     * @return string|null why the value of a constant it reads cannot be followed
     */
    public function foldedReads(ClassConstFetch|ConstFetch $fetch, ?ClassReflection $context): ?string
    {
        $seen = [];
        $this->unfollowed = [null];
        try {
            $types = $context === null ? InitializerExprContext::createEmpty() : InitializerExprContext::fromClassReflection($context);
            $this->walk($fetch, $types, $context, 'A PHPDoc type', $seen, false);

            return $this->unfollowed();
        } finally {
            $this->unfollowed = null;
        }
    }

    private function unfollowed(): ?string
    {
        return $this->unfollowed[0] ?? null;
    }

    /**
     * @param array<string, true> $seen
     * @param bool $deprecations whether what runs the error handler here runs it where the folded value is read
     */
    private function constant(ClassConstantReflection $constant, array &$seen, bool $deprecations): ?string
    {
        $owner = $constant->getDeclaringClass();
        $label = sprintf('%s::%s', $owner->getDisplayName(), $constant->getName());
        if (self::visited($seen, 'class:' . strtolower($label), $deprecations)) {
            return null;
        }

        if ($deprecations && self::hasDeprecatedAttribute($constant->getAttributes())) {
            return $this->deprecated('Constant ' . $label);
        }

        // The walk runs even when the type check refuses: that check folds the initializer through PHPStan,
        // so the constants it reads decide the refusal and are recorded by the visits of the walk.
        $typed = $this->typedRefusal($constant);
        $walked = $this->walk($constant->getValueExpr(), InitializerExprContext::fromClassReflection($owner), $owner, 'An initializer in ' . $owner->getDisplayName(), $seen, $deprecations);

        return $typed ?? $walked;
    }

    /**
     * @param array<string, true> $seen
     */
    private function enumCase(ClassReflection $enum, string $case, array &$seen, bool $deprecations): ?string
    {
        $label = sprintf('%s::%s', $enum->getDisplayName(), $case);
        if (self::visited($seen, 'class:' . strtolower($label), $deprecations)) {
            return null;
        }

        if ($deprecations && self::hasDeprecatedAttribute($enum->getEnumCase($case)->getAttributes())) {
            return $this->deprecated('Enum case ' . $label);
        }

        $native = $enum->getNativeReflection();
        if (!$enum->isBackedEnum() || !$native instanceof ReflectionEnum) {
            return null;
        }
        $value = $native->getCase($case);

        return $value instanceof ReflectionEnumBackedCase
            ? $this->walk($value->getValueExpression(), InitializerExprContext::fromClassReflection($enum), $enum, 'An initializer in ' . $enum->getDisplayName(), $seen, $deprecations)
            : null;
    }

    /**
     * @param array<string, true> $seen
     */
    private function tableConstant(ClassConstantReflection $constant, array &$seen): ?string
    {
        $owner = $constant->getDeclaringClass();
        if (self::visited($seen, 'table:' . strtolower(sprintf('%s::%s', $owner->getName(), $constant->getName())), true)) {
            return null;
        }
        return $this->tableInitializer($constant->getValueExpr(), InitializerExprContext::fromClassReflection($owner), $owner, 'An initializer in ' . $owner->getDisplayName(), $seen);
    }

    /**
     * @param array<string, true> $seen
     */
    private function tableInitializer(Expr $initializer, InitializerExprContext $types, ?ClassReflection $class, string $where, array &$seen): ?string
    {
        $nodes = (new NodeFinder())->find(
            $initializer,
            static fn (Node $node): bool => $node instanceof Expr\Array_ || $node instanceof BinaryOp\Plus || $node instanceof ClassConstFetch || $node instanceof ConstFetch,
        );
        // Every node is visited even after a refusal, as in walk(): the folded types that decide a
        // refusal read constants of other files, which are recorded by the visits that come later.
        $first = null;
        foreach ($nodes as $node) {
            $refusal = match (true) {
                $node instanceof Expr\Array_ => $this->mixedKeysRefusal($node, $types, $where),
                $node instanceof BinaryOp\Plus => !$this->initializers->getType($node->left, $types)->isArray()->no() || !$this->initializers->getType($node->right, $types)->isArray()->no()
                    ? sprintf('%s joins arrays with +, which PHPStan folds with the keys in another order than PHP. Write the table in full, or join string-keyed tables with [...self::A, ...self::B], which does not behave like + when a key is in both.', $where)
                    : null,
                $node instanceof ClassConstFetch => $this->tableClassConstant($node, $class, $seen),
                $node instanceof ConstFetch => $this->tableGlobalConstant($node, $types, $seen),
                default => null,
            };
            $first ??= $refusal;
        }
        return $first;
    }

    /**
     * A spread numbers the int keys it brings at the next free key, like an item without a key.
     */
    private function mixedKeysRefusal(Expr\Array_ $array, InitializerExprContext $types, string $where): ?string
    {
        $keyed = false;
        $unkeyed = false;
        $spread = false;
        foreach ($array->items as $item) {
            if ($item->unpack) {
                $spread = $spread || !$this->initializers->getType($item->value, $types)->getIterableKeyType()->isInteger()->no();
            } elseif ($item->key === null) {
                $unkeyed = true;
            } else {
                $keyed = true;
            }
        }
        if (!$keyed || (!$unkeyed && !$spread)) {
            return null;
        }
        return $unkeyed
            ? sprintf('%s mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.', $where)
            : sprintf('%s mixes items with a key and a spread of int keys, which numbers them like items without a key, and PHPStan does not number them as PHP does after a negative key or a key near PHP_INT_MAX. Write every key instead of the spread.', $where);
    }

    /**
     * @param array<string, true> $seen
     */
    private function tableClassConstant(ClassConstFetch $fetch, ?ClassReflection $context, array &$seen): ?string
    {
        if (!$fetch->class instanceof Name || !$fetch->name instanceof Identifier || strtolower($fetch->name->toString()) === 'class') {
            return null;
        }
        $class = match (strtolower($fetch->class->toString())) {
            'self', 'static' => $context,
            'parent' => $context?->getParentClass(),
            default => $this->lookups->hasClass($fetch->class->toString()) ? $this->lookups->getClass($fetch->class->toString()) : null,
        };
        $name = $fetch->name->toString();
        if ($class !== null && $class->isEnum() && $class->hasEnumCase($name)) {
            return $this->tableEnumCase($class, $name, $seen);
        }
        // What cannot be resolved is refused or accepted by the other checks.
        if ($class === null || !$class->hasConstant($name)) {
            return null;
        }
        return $this->tableConstant($class->getConstant($name), $seen);
    }

    /**
     * The backing value of a case is read through ->value, so it is a table read like a constant.
     *
     * @param array<string, true> $seen
     */
    private function tableEnumCase(ClassReflection $enum, string $case, array &$seen): ?string
    {
        if (self::visited($seen, 'table:' . strtolower(sprintf('%s::%s', $enum->getName(), $case)), true)) {
            return null;
        }
        $native = $enum->getNativeReflection();
        $value = $enum->isBackedEnum() && $native instanceof ReflectionEnum ? $native->getCase($case) : null;

        return $value instanceof ReflectionEnumBackedCase
            ? $this->tableInitializer($value->getValueExpression(), InitializerExprContext::fromClassReflection($enum), $enum, 'An initializer in ' . $enum->getDisplayName(), $seen)
            : null;
    }

    /**
     * @param array<string, true> $seen
     */
    private function tableGlobalConstant(ConstFetch $fetch, InitializerExprContext $types, array &$seen): ?string
    {
        if (in_array(strtolower($fetch->name->toString()), ['true', 'false', 'null'], true) || !$this->lookups->hasConstant($fetch->name, $types)) {
            return null;
        }
        $constant = $this->lookups->getConstant($fetch->name, $types);
        if ($constant->isBuiltin()->yes() || self::visited($seen, 'table:global:' . $constant->getName(), true)) {
            return null;
        }
        $initializer = $this->globalInitializer($constant);
        return is_string($initializer)
            ? null
            : $this->tableInitializer($initializer, InitializerExprContext::createEmpty(), null, 'The initializer of constant ' . $constant->getName(), $seen);
    }

    /**
     * A constant can be reached twice, once where its deprecation matters and once where it does not.
     *
     * @param array<string, true> $seen
     */
    private static function visited(array &$seen, string $key, bool $deprecations): bool
    {
        $key = ($deprecations ? 'd:' : 'p:') . $key;
        if (isset($seen[$key])) {
            return true;
        }
        $seen[$key] = true;

        return false;
    }

    /**
     * @param ClassReflection|null $class the class whose constant or case this initializer is, for self:: and parent::
     * @param string $where how a refusal names this initializer
     * @param array<string, true> $seen
     */
    private function walk(Expr $initializer, InitializerExprContext $types, ?ClassReflection $class, string $where, array &$seen, bool $deprecations): ?string
    {
        $nodes = (new NodeFinder())->find(
            $initializer,
            static fn (Node $node): bool => $node instanceof Concat || $node instanceof Cast\String_ || self::isOrdering($node) || self::intOperands($node) !== [] || self::arrayKeys($node) !== [] || $node instanceof ClassConstFetch || $node instanceof ConstFetch,
        );

        // Every node is visited even after a refusal: a conversion check folds the constants
        // under it through PHPStan, so the files they come from decide the refusal and must
        // be recorded by the visits of those constants, which come later in pre-order.
        $first = null;
        foreach ($nodes as $node) {
            $refusal = match (true) {
                $node instanceof Concat => $this->floatToString([$node->left, $node->right], $types, $where),
                $node instanceof Cast\String_ => $this->floatToString([$node->expr], $types, $where),
                self::isOrdering($node) => $this->floatComparedToString($node, $types, $where),
                self::intOperands($node) !== [] => $deprecations ? $this->floatToInt(self::intOperands($node), $types, $where) ?? $this->nullKey(self::arrayKeys($node), $types, $where) : null,
                $node instanceof ClassConstFetch => $this->classConstant($node, $types, $class, $where, $seen, $deprecations),
                $node instanceof ConstFetch => $this->globalConstant($node, $types, $where, $seen, $deprecations),
                default => null,
            };
            $first ??= $refusal;
        }

        return $first;
    }

    /**
     * `==` and `!=` are left out: a finite float prints as a numeric string, which never
     * equals a non-numeric one, and INF and NAN print the same at every precision.
     *
     * @phpstan-assert-if-true BinaryOp $node
     */
    private static function isOrdering(Node $node): bool
    {
        return $node instanceof BinaryOp\Smaller
            || $node instanceof BinaryOp\SmallerOrEqual
            || $node instanceof BinaryOp\Greater
            || $node instanceof BinaryOp\GreaterOrEqual
            || $node instanceof BinaryOp\Spaceship;
    }

    /**
     * PHP 8 orders a float and a non-numeric string by printing the float, so the answer depends on its digits.
     */
    private function floatComparedToString(BinaryOp $comparison, InitializerExprContext $types, string $where): ?string
    {
        $left = $this->initializers->getType($comparison->left, $types);
        $right = $this->initializers->getType($comparison->right, $types);
        $mixes = static fn (Type $float, Type $string): bool => !$float->isFloat()->no() && !$string->isString()->no();

        return $mixes($left, $right) || $mixes($right, $left) ? $this->floatPrinted($where) : null;
    }

    /**
     * The operands that PHP converts to an int: those of the bitwise operators, the shifts
     * and `%`, an array key and an array offset.
     *
     * @return list<Expr>
     */
    private static function intOperands(Node $node): array
    {
        return match (true) {
            $node instanceof BinaryOp\BitwiseAnd, $node instanceof BinaryOp\BitwiseOr, $node instanceof BinaryOp\BitwiseXor,
            $node instanceof BinaryOp\ShiftLeft, $node instanceof BinaryOp\ShiftRight, $node instanceof BinaryOp\Mod => [$node->left, $node->right],
            $node instanceof Expr\BitwiseNot => [$node->expr],
            $node instanceof ArrayItem && $node->key !== null => [$node->key],
            $node instanceof Expr\ArrayDimFetch && $node->dim !== null => [$node->dim],
            default => [],
        };
    }

    /**
     * @return list<Expr>
     */
    private static function arrayKeys(Node $node): array
    {
        return match (true) {
            $node instanceof ArrayItem && $node->key !== null => [$node->key],
            $node instanceof Expr\ArrayDimFetch && $node->dim !== null => [$node->dim],
            default => [],
        };
    }

    /**
     * PHP 8.5 reports `null` as an array key as deprecated, and the key is the empty string.
     *
     * @param list<Expr> $keys
     */
    private function nullKey(array $keys, InitializerExprContext $types, string $where): ?string
    {
        foreach ($keys as $key) {
            if (!$this->initializers->getType($key, $types)->isNull()->no()) {
                return sprintf('%s uses null as an array key, which PHP 8.5 reports as deprecated, running the error handler. Write the key as \'\'.', $where);
            }
        }
        return null;
    }

    /**
     * From PHP 8.1 on, converting a float to an int implicitly runs the error handler
     * unless the float holds an integer in the range of int.
     *
     * @param list<Expr> $operands
     */
    private function floatToInt(array $operands, InitializerExprContext $types, string $where): ?string
    {
        foreach ($operands as $operand) {
            if (!$this->initializers->getType($operand, $types)->isFloat()->no()) {
                return sprintf(
                    '%s converts a float to an int implicitly, which runs the error handler unless the float holds an integer in the range of int.',
                    $where,
                );
            }
        }

        return null;
    }

    /**
     * @param list<Expr> $operands
     */
    private function floatToString(array $operands, InitializerExprContext $types, string $where): ?string
    {
        foreach ($operands as $operand) {
            if (!$this->initializers->getType($operand, $types)->isFloat()->no()) {
                return $this->floatPrinted($where);
            }
        }

        return null;
    }

    private function floatPrinted(string $where): string
    {
        return sprintf(
            '%s converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.',
            $where,
        );
    }

    /**
     * @param array<string, true> $seen
     */
    private function classConstant(ClassConstFetch $fetch, InitializerExprContext $types, ?ClassReflection $context, string $where, array &$seen, bool $deprecations): ?string
    {
        if (!$fetch->class instanceof Name || !$fetch->name instanceof Identifier) {
            return sprintf('%s reads a class constant dynamically.', $where);
        }
        $name = $fetch->name->toString();
        if (strtolower($name) === 'class') {
            return null;
        }

        $class = match (strtolower($fetch->class->toString())) {
            'self', 'static' => $context,
            'parent' => $context?->getParentClass(),
            default => $this->lookups->hasClass($fetch->class->toString()) ? $this->lookups->getClass($fetch->class->toString()) : null,
        };
        if ($class === null) {
            return sprintf('%s reads a constant of %s, which cannot be resolved.', $where, $fetch->class->toString());
        }

        if ($class->isEnum() && $class->hasEnumCase($name)) {
            return $this->enumCase($class, $name, $seen, $deprecations);
        }
        if (!$class->hasConstant($name)) {
            return sprintf('%s reads %s::%s, which cannot be resolved.', $where, $class->getDisplayName(), $name);
        }

        $constant = $class->getConstant($name);
        // The walk runs even when the constant is refused here, so that the files it reads are recorded.
        $widened = $this->widenedRefusal($fetch, $constant, $types, $where);
        $walked = $this->constant($constant, $seen, $deprecations);

        return $widened ?? $walked;
    }

    /**
     * PHP stores `const float F = 5;` as 5.0, and so does PHPStan when F is read directly, but it folds
     * another initializer that reads F (`['a' => self::F]`, `self::F === 5`) with the int 5.
     */
    private function widenedRefusal(ClassConstFetch $fetch, ClassConstantReflection $constant, InitializerExprContext $types, string $where): ?string
    {
        $native = $constant->getNativeType();
        if (
            !$constant->hasNativeType()
            || $native === null
            || !$native->isSuperTypeOf(new IntegerType())->no()
            || $native->isSuperTypeOf(new FloatType())->no()
        ) {
            return null;
        }
        $folded = $this->initializers->getType($fetch, $types);
        if ($folded->isInteger()->no()) {
            return null;
        }

        return sprintf(
            '%s reads %s::%s, which is declared %s and written as the int %s: PHP turns it into a float, but PHPStan reads it there as the int. Write the value of %s as a float.',
            $where,
            $constant->getDeclaringClass()->getDisplayName(),
            $constant->getName(),
            $native->describe(VerbosityLevel::typeOnly()),
            $folded->describe(VerbosityLevel::value()),
            $constant->getName(),
        );
    }

    /**
     * @param array<string, true> $seen
     */
    private function globalConstant(ConstFetch $fetch, InitializerExprContext $types, string $where, array &$seen, bool $deprecations): ?string
    {
        if (in_array(strtolower($fetch->name->toString()), ['true', 'false', 'null'], true)) {
            return null;
        }
        // Resolved as PHPStan resolves it when it folds the initializer, namespace fallback included.
        if (!$this->lookups->hasConstant($fetch->name, $types)) {
            return sprintf('%s reads the constant %s, which cannot be resolved.', $where, $fetch->name->toString());
        }

        $constant = $this->lookups->getConstant($fetch->name, $types);
        if (self::visited($seen, 'global:' . $constant->getName(), $deprecations)) {
            return null;
        }
        if ($deprecations && (self::hasDeprecatedAttribute($constant->getAttributes()) || $constant->isDeprecated()->yes())) {
            return $this->deprecated('Constant ' . $constant->getName());
        }
        if ($constant->isBuiltin()->yes()) {
            return null;
        }

        $initializer = $this->globalInitializer($constant);
        if (is_string($initializer)) {
            if ($this->unfollowed !== null) {
                $this->unfollowed[0] ??= sprintf('the constant %s, whose definition cannot be followed (%s)', $constant->getName(), $initializer);
            }

            return $this->unchecked($constant->getName(), $initializer);
        }

        // Every name in the initializer is fully qualified by globalInitializer(), so no namespace is needed.
        return $this->walk($initializer, InitializerExprContext::createEmpty(), null, 'The initializer of constant ' . $constant->getName(), $seen, false);
    }

    /**
     * The value expression of a user global constant, read from the file that defines it:
     * a `const` statement or a `define()` call at the top level, found exactly once.
     * PHPStan re-analyses the files that read the constant when that expression changes,
     * since it is part of the exported nodes of the file (ExportedNodeResolver).
     */
    private function globalInitializer(ConstantReflection $constant): Expr|string
    {
        $name = $constant->getName();
        if (array_key_exists($name, $this->globalInitializers)) {
            [$initializer, $dependencies] = $this->globalInitializers[$name];
            $this->lookups->replay($dependencies);

            return $initializer;
        }

        $this->globalInitializers[$name] = $this->lookups->capture(fn (): Expr|string => $this->findInitializer($constant));

        return $this->globalInitializers[$name][0];
    }

    private function findInitializer(ConstantReflection $constant): Expr|string
    {
        $name = $constant->getName();
        $file = $constant->getFileName();
        $statements = $file === null ? 'no file defines it' : $this->sources->tryParse($file);
        if (is_string($statements)) {
            return $statements;
        }

        $found = [];
        foreach ($statements as $statement) {
            $inner = $statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement];
            foreach ($inner as $node) {
                if ($node instanceof Stmt\Const_) {
                    foreach ($node->consts as $const) {
                        if (self::sameConstant(($const->namespacedName ?? $const->name)->toString(), $name)) {
                            $found[] = $const->value;
                        }
                    }
                }
                $define = $node instanceof Stmt\Expression ? self::defined($node->expr) : null;
                if ($define !== null && self::sameConstant($define[0], $name)) {
                    $found[] = $define[1];
                }
            }
        }
        if (count($found) !== 1) {
            return sprintf('it is not defined exactly once at the top level of %s', $file);
        }

        // A copy: the parsed statements are shared with the other readers of the file.
        $initializer = (new NodeTraverser(new CloningVisitor()))->traverse([$found[0]])[0] ?? null;
        if (!$initializer instanceof Expr) {
            return sprintf('its initializer in %s cannot be copied', $file);
        }
        foreach ((new NodeFinder())->findInstanceOf($initializer, ConstFetch::class) as $fetch) {
            $fetch->name = $this->fullyQualified($fetch->name);
        }

        return $initializer;
    }

    /**
     * @return array{string, Expr}|null
     */
    private static function defined(Expr $expr): ?array
    {
        if (!$expr instanceof FuncCall || !$expr->name instanceof Name || strtolower($expr->name->getLast()) !== 'define') {
            return null;
        }
        $args = $expr->args;
        if (count($args) < 2 || !$args[0] instanceof Arg || !$args[1] instanceof Arg || !$args[0]->value instanceof String_) {
            return null;
        }

        return [ltrim($args[0]->value->value, '\\'), $args[1]->value];
    }

    /**
     * The namespace of a constant name is case-insensitive, the rest is not.
     */
    private static function sameConstant(string $a, string $b): bool
    {
        $a = ltrim($a, '\\');
        $b = ltrim($b, '\\');
        $split = static function (string $name): array {
            $position = strrpos($name, '\\');

            return $position === false ? ['', $name] : [strtolower(substr($name, 0, $position)), substr($name, $position + 1)];
        };

        return $split($a) === $split($b);
    }

    /**
     * An unqualified constant in a namespace reads the namespaced constant when there is one, and the global one otherwise.
     */
    private function fullyQualified(Name $name): Name\FullyQualified
    {
        $namespaced = $name->getAttribute('namespacedName');
        if (!$name->isFullyQualified() && $namespaced instanceof Name && $this->lookups->hasConstant(new Name\FullyQualified($namespaced->toString()), null)) {
            return new Name\FullyQualified($namespaced->toString());
        }

        return new Name\FullyQualified($name->toString());
    }

    private function unchecked(string $constant, string $reason): string
    {
        return sprintf('The initializer of constant %s cannot be checked for a float converted to a string: %s.', $constant, $reason);
    }

    private function deprecated(string $subject): string
    {
        return sprintf('%s is deprecated: reading it triggers a deprecation notice, which runs the error handler.', $subject);
    }
}

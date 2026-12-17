<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * A PHPDoc type that names a constant (`int<0, Limits::MAX>`, `key-of<self::T>`, `value-of<Status>`) is
 * resolved by PHPStan from its own fold of the initializer, before the translation sees it. The type is
 * accepted only when that fold is exactly the value {@see ConstantEvaluator} computes, which is PHP's,
 * or, for a value that depends on the platform, when the fold contains the value of the platform being
 * proven: this is the one place that reads PHPStan's fold, and only to refuse when it does not hold the
 * value.
 */
final class PhpDocFold
{
    public function __construct(private readonly InitializerExprTypeResolver $initializers)
    {
    }

    /**
     * What PHPStan folds the constant or case to, described, when it is not exactly the value; null when it is.
     */
    public function difference(ClassReflection $class, string $name, mixed $value): ?string
    {
        if ($class->isEnum() && $class->hasEnumCase($name)) {
            if (!$class->isBackedEnum()) {
                return $value instanceof EnumCaseValue ? null : 'an enum case';
            }
            $folded = $class->getEnumCase($name)->getBackingValueType();
        } else {
            $folded = $this->constantFold($class, $name);
        }
        if ($folded !== null && self::same($folded, $value)) {
            return null;
        }

        return $folded === null ? 'nothing' : $folded->describe(VerbosityLevel::precise());
    }

    /**
     * For a constant or case whose value was evaluated for one platform: what PHPStan folds it to, described,
     * when the fold does not contain that value; null when it does. PHPStan folds a platform constant to a
     * union that holds the value of every system, so the type it gives the callers holds on each platform
     * exactly when it contains that platform's value.
     */
    public function containment(ClassReflection $class, string $name, mixed $value): ?string
    {
        if ($class->isEnum() && $class->hasEnumCase($name)) {
            if (!$class->isBackedEnum()) {
                return $value instanceof EnumCaseValue ? null : 'an enum case';
            }
            $folded = $class->getEnumCase($name)->getBackingValueType();
        } else {
            $folded = $this->constantFold($class, $name);
        }
        if ($folded !== null && self::contains($folded, $value)) {
            return null;
        }

        return $folded === null ? 'nothing' : $folded->describe(VerbosityLevel::precise());
    }

    /**
     * The same for a global constant named in a PHPDoc type and its value on one platform. The fold is the
     * one of a constant expression that reads the name, which PHPStan builds from literals of its own source
     * for the platform constants, never from the PHP that runs the analysis.
     */
    public function globalContainment(string $name, string $value): ?string
    {
        $folded = $this->initializers->getType(new ConstFetch(new FullyQualified($name)), InitializerExprContext::createEmpty());
        if (self::contains($folded, $value)) {
            return null;
        }

        return $folded->describe(VerbosityLevel::precise());
    }

    private function constantFold(ClassReflection $class, string $name): Type
    {
        $constant = $class->getConstant($name);

        return $this->initializers->getType(
            $constant->getValueExpr(),
            InitializerExprContext::fromClassReflection($constant->getDeclaringClass()),
        );
    }

    /**
     * Whether $value is one of the values of $fold. It is decided only through the constant members of the
     * fold: a fold string contains nothing.
     */
    private static function contains(Type $fold, mixed $value): bool
    {
        if (is_array($value)) {
            // A non-empty-array or list accessory narrows the shapes of getConstantArrays(), which do not carry it.
            if (
                !$fold->isConstantArray()->yes()
                || ($value === [] && $fold->isIterableAtLeastOnce()->yes())
                || ($fold->isList()->yes() && !array_is_list($value))
            ) {
                return false;
            }
            foreach ($fold->getConstantArrays() as $array) {
                if (self::containsArray($array, $value)) {
                    return true;
                }
            }

            return false;
        }
        if ($value instanceof EnumCaseValue) {
            if (!$fold->isObject()->yes()) {
                return false;
            }
            foreach ($fold->getEnumCases() as $case) {
                if (strcasecmp($case->getClassName(), $value->enum) === 0 && $case->getEnumCaseName() === $value->case) {
                    return true;
                }
            }

            return false;
        }
        if (!$fold->isConstantScalarValue()->yes()) {
            return false;
        }
        foreach ($fold->getConstantScalarValues() as $folded) {
            // As same() compares them: by their bits for floats, so -0.0 is not 0.0, and an int is never a float.
            if (is_float($value) ? is_float($folded) && pack('E', $folded) === pack('E', $value) : $folded === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the shape holds the array with its keys in PHP's order: each key of the array is the next key
     * of the shape identical to it, and the keys of the shape skipped on the way or left after the last one
     * are optional.
     *
     * @param array<int|string, mixed> $value
     */
    private static function containsArray(ConstantArrayType $shape, array $value): bool
    {
        $keys = $shape->getKeyTypes();
        $values = $shape->getValueTypes();
        $optional = $shape->getOptionalKeys();
        $position = 0;
        foreach ($value as $key => $element) {
            while ($position < count($keys) && $keys[$position]->getValue() !== $key) {
                if (!in_array($position, $optional, true)) {
                    return false;
                }
                $position++;
            }
            if ($position === count($keys) || !self::contains($values[$position], $element)) {
                return false;
            }
            $position++;
        }
        for (; $position < count($keys); $position++) {
            if (!in_array($position, $optional, true)) {
                return false;
            }
        }

        return true;
    }

    private static function same(Type $type, mixed $value): bool
    {
        if (is_array($value)) {
            return self::sameArray($type, $value);
        }
        if ($value instanceof EnumCaseValue) {
            $cases = $type->getEnumCases();

            return count($cases) === 1 && $type->isObject()->yes()
                && strcasecmp($cases[0]->getClassName(), $value->enum) === 0
                && $cases[0]->getEnumCaseName() === $value->case;
        }
        $scalars = $type->getConstantScalarValues();
        if (count($scalars) !== 1) {
            return false;
        }
        $folded = $scalars[0];

        return is_float($value)
            ? is_float($folded) && pack('E', $folded) === pack('E', $value)
            : $folded === $value;
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private static function sameArray(Type $type, array $value): bool
    {
        $arrays = $type->getConstantArrays();
        if (count($arrays) !== 1 || !$type->isConstantArray()->yes() || $arrays[0]->getOptionalKeys() !== []) {
            return false;
        }
        $type = $arrays[0];
        $keys = $type->getKeyTypes();
        $values = $type->getValueTypes();
        if (count($keys) !== count($value)) {
            return false;
        }
        $position = 0;
        foreach ($value as $key => $element) {
            if ($keys[$position]->getValue() !== $key || !self::same($values[$position], $element)) {
                return false;
            }
            $position++;
        }

        return true;
    }
}

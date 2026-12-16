<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * A PHPDoc type that names a constant (`int<0, Limits::MAX>`, `key-of<self::T>`, `value-of<Status>`) is
 * resolved by PHPStan from its own fold of the initializer, before the translation sees it. The type is
 * accepted only when that fold is exactly the value {@see ConstantEvaluator} computes, which is PHP's:
 * this is the one place that reads PHPStan's fold, and only to refuse when it differs.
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
            $constant = $class->getConstant($name);
            $folded = $this->initializers->getType(
                $constant->getValueExpr(),
                InitializerExprContext::fromClassReflection($constant->getDeclaringClass()),
            );
        }
        if ($folded !== null && self::same($folded, $value)) {
            return null;
        }

        return $folded === null ? 'nothing' : $folded->describe(VerbosityLevel::precise());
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

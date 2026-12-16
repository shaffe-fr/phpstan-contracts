<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\RelativeNames;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/*
 * Relative and qualified names in contract strings, in a namespace that declares none of the names
 * they end in. PHP reads each of them in this namespace only, where it is not declared: it throws an
 * Error for the constants, functions and the class, and refuses to compile \self, namespace\self and
 * \static. So none of these contracts may be proven.
 */
final class RelativeNames
{
    public const X = 1;

    #[Ensures('$result === namespace\PHP_INT_MAX')]
    public static function relativeConstant(): int
    {
        return PHP_INT_MAX;
    }

    #[Requires('$x > namespace\PHP_INT_MIN')]
    #[Ensures('$result === $x')]
    public static function relativeConstantInRequires(int $x): int
    {
        return $x;
    }

    /** A contract reads PHP_INT_SIZE only through a class constant, so the advice says so. */
    #[Ensures('$result === namespace\PHP_INT_SIZE')]
    public static function relativeIntSize(): int
    {
        return 8;
    }

    /** A class constant cannot be named 1_PI, so the advised one keeps the whole name. */
    #[Ensures('$result < namespace\M_1_PI')]
    public static function relativeMathConstant(): float
    {
        return 0.25;
    }

    #[Ensures('$result === namespace\strlen($s)')]
    public static function relativeStrlen(string $s): int
    {
        return strlen($s);
    }

    #[Ensures('namespace\in_array($result, [1, 2], true)')]
    public static function relativeInArray(): int
    {
        return 1;
    }

    #[Ensures('$result === namespace\implies(true, true)')]
    public static function relativeImplies(): bool
    {
        return true;
    }

    #[Ensures('namespace\true')]
    public static function relativeTrue(): int
    {
        return 1;
    }

    #[Ensures('$result === namespace\null')]
    public static function relativeNull(): ?int
    {
        return null;
    }

    #[Requires('namespace\false')]
    #[Ensures('$result === 1')]
    public static function relativeFalseInRequires(): int
    {
        return 1;
    }

    #[Ensures('$result === (namespace\true ? 1 : 2)')]
    public static function relativeTrueInATernary(): int
    {
        return 1;
    }

    #[Ensures('match (namespace\true) { $result === 1 => true, default => false }')]
    public static function relativeTrueAsAMatchSubject(): int
    {
        return 1;
    }

    #[Ensures('$result === namespace\Lim::MAX')]
    public static function relativeClass(): int
    {
        return 5;
    }

    #[Ensures('$result === \self::X')]
    public static function fullyQualifiedSelf(): int
    {
        return 1;
    }

    #[Ensures('$result === namespace\self::X')]
    public static function relativeSelf(): int
    {
        return 1;
    }

    #[Ensures('$result === \static::X')]
    public static function fullyQualifiedStatic(): int
    {
        return 1;
    }

    #[Ensures('\Nope\in_array($result, [1], true)')]
    public static function fullyQualifiedFunctionOfAnotherNamespace(): int
    {
        return 1;
    }

    #[Ensures('Nope\in_array($result, [1], true)')]
    public static function qualifiedFunction(): int
    {
        return 1;
    }
}

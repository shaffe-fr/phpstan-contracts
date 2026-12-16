<?php

declare(strict_types=1);

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/*
 * The contracts of RelativeNames in the global namespace, where `namespace\` names the global namespace:
 * PHP reads each relative name as the built-in constant, function, keyword or the global class Lim. A
 * qualified name is still read in its own namespace, Nope, which declares nothing.
 */
final class RelativeNamesInTheGlobalNamespace
{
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

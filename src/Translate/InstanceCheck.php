<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * What `$x instanceof C` says about a value whose static class is a member `M` of a union: true for
 * every value of the member, false for every value, or a question the type cannot answer, because a
 * subclass of `M` can differ from `M` itself.
 *
 * A value of class `M` is a `C` when `M` is `C` or extends or implements it, and so is every subclass
 * of `M`. When `M` is not, a subclass of `M` can still be a `C` in two cases: `C` is an interface the
 * subclass implements, or `C` is itself a subclass of `M`. A final class (and an enum) has no subclass.
 */
final class InstanceCheck
{
    public const Always = 'always';
    public const Never = 'never';
    public const Undecided = 'undecided';

    /**
     * Whether a class that is not an enum can implement this interface: `UnitEnum` and `BackedEnum` are only for enums.
     */
    public static function isImplementable(string $interface, bool $isInterface): bool
    {
        return $isInterface && !in_array(strtolower(ltrim($interface, '\\')), ['unitenum', 'backedenum'], true);
    }

    /**
     * @param bool $memberIsTarget `M` is `C`, or extends or implements it
     * @param bool $memberFinal `M` has no subclass: it is final, or an enum
     * @param bool $targetIsInterface `C` is an interface that a class can implement, see {@see self::isImplementable()}
     * @param bool $targetExtendsMember `C` is a subclass of `M`
     * @return self::Always|self::Never|self::Undecided
     */
    public static function decide(bool $memberIsTarget, bool $memberFinal, bool $targetIsInterface, bool $targetExtendsMember): string
    {
        if ($memberIsTarget) {
            return self::Always;
        }

        return !$memberFinal && ($targetIsInterface || $targetExtendsMember) ? self::Undecided : self::Never;
    }
}

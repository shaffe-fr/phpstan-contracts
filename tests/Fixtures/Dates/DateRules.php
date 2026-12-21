<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\Dates;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

final class DateRules
{
    #[Ensures('$result === ($context->firstValidatedOrderAt === null)')]
    public static function isFirstOrder(CustomerContext $context): bool
    {
        return $context->firstValidatedOrderAt === null;
    }

    #[Ensures('implies($result, $context->orderCount > 0)')]
    public static function allowsRepeatCode(bool $requiresFirstOrder, CustomerContext $context): bool
    {
        if ($requiresFirstOrder && $context->firstValidatedOrderAt !== null) {
            return false;
        }

        return $context->orderCount > 0;
    }

    #[Ensures('$result === ($context->firstValidatedOrderAt !== null)')]
    public static function isFirstOrderBroken(CustomerContext $context): bool
    {
        return $context->firstValidatedOrderAt === null;
    }

    #[Ensures('$result === ($at === null)')]
    public static function parameterIsNull(?\DateTimeInterface $at): bool
    {
        return is_null($at);
    }

    #[Ensures('$result === isset($only->at)')]
    public static function onlyPropertyIsSet(DateOnly $only): bool
    {
        return isset($only->at);
    }

    #[Ensures('$result === ($at !== null)')]
    public static function subclassWithState(?LaterDate $at): bool
    {
        return $at !== null;
    }

    #[Ensures('$result === true')]
    public static function narrowedLocal(\DateTimeImmutable $at): bool
    {
        $copy = $at;

        return $copy !== null;
    }

    #[Ensures('$result >= 0')]
    public static function methodCall(\DateTimeImmutable $at): int
    {
        return (int) $at->format('Y');
    }

    #[Ensures('$result === true')]
    public static function orderComparison(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a < $b;
    }

    #[Ensures('$result === true')]
    public static function identity(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a === $b;
    }

    #[Ensures('$result === true')]
    public static function passedToAFunction(\DateTimeImmutable $a): bool
    {
        return is_object($a);
    }

    #[Ensures('$result === null')]
    public static function returned(?\DateTimeImmutable $a): ?\DateTimeImmutable
    {
        return $a === null ? null : $a;
    }

    /**
     * @param list<\DateTimeImmutable> $dates
     */
    #[Ensures('$result === true')]
    public static function inAList(array $dates, \DateTimeImmutable $at): bool
    {
        return in_array($at, $dates, true);
    }

    #[Ensures('$result === true')]
    public static function inAUnion(\DateTimeImmutable|int $at): bool
    {
        return is_int($at);
    }

    #[Ensures('$result === 0')]
    public static function propertyOfTheDate(LaterDate $at): int
    {
        return $at->precision;
    }

    /**
     * Two contexts with dates are two objects: in_array() with strict compares them by identity.
     *
     * @param list<CustomerContext> $contexts
     */
    #[Ensures('$result === true')]
    public static function contextInAList(array $contexts, CustomerContext $context): bool
    {
        return in_array($context, $contexts, true);
    }

    #[Ensures('$result === null')]
    public static function constructed(): ?\DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    #[Ensures('$result === ($at !== null)')]
    public static function instanceOfTheInterface(?\DateTimeInterface $at): bool
    {
        return $at instanceof \DateTimeInterface;
    }

    #[Ensures('$result === true')]
    public static function instanceOfASubclass(\DateTimeInterface $at): bool
    {
        return $at instanceof \DateTimeImmutable;
    }

    #[Ensures('$result === false')]
    public static function instanceOfAClassOfAnInterface(Stamp $at): bool
    {
        return $at instanceof \DateTime;
    }

    #[Ensures('$result === 1')]
    public static function matchOnADate(\DateTimeImmutable $at, \DateTimeImmutable $other): int
    {
        return match ($at) {
            $other => 1,
            default => 2,
        };
    }

    #[Ensures('$result === true')]
    public static function coalesce(?\DateTimeImmutable $at, \DateTimeImmutable $fallback): bool
    {
        $date = $at ?? $fallback;

        return $date !== null;
    }

    #[Ensures('$result === ($context->firstValidatedOrderAt === null)')]
    public static function passedToAHelper(CustomerContext $context): bool
    {
        return self::isMissing($context->firstValidatedOrderAt);
    }

    private static function isMissing(?\DateTimeImmutable $at): bool
    {
        return $at === null;
    }
}

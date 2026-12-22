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

    #[Ensures('$result === !($until < $now)')]
    #[Ensures('$result === ($now <= $until)')]
    #[Ensures('$result === ($now < $until || $now == $until)')]
    #[Ensures('implies($now != $until && $result, $until > $now)')]
    public static function isStillValid(\DateTimeImmutable $until, \DateTimeInterface $now): bool
    {
        return $until >= $now;
    }

    /** The bounds of a period, each of which can be open. */
    #[Requires('$from === null || $to === null || $from <= $to')]
    #[Ensures('implies($from !== null && $at < $from, !$result)')]
    #[Ensures('implies($from === null && $to === null, $result)')]
    #[Ensures('implies($to !== null && $from !== null && $at == $from && $from != $to, $result)')]
    public static function isWithin(?LaterDate $from, ?\DateTime $to, \DateTimeInterface $at): bool
    {
        if ($from !== null && $from > $at) {
            return false;
        }

        return $to === null || $at < $to;
    }

    #[Ensures('implies($a < $b && $b < $c, $result)')]
    public static function isTransitive(\DateTimeImmutable $a, \DateTimeImmutable $b, LaterDate $c): bool
    {
        return $a < $c;
    }

    #[Ensures('$result === ($until >= $now)')]
    public static function isStillValidBroken(\DateTimeImmutable $until, \DateTimeImmutable $now): bool
    {
        return $until > $now;
    }

    #[Ensures('$result === ($context->firstValidatedOrderAt !== null && $context->firstValidatedOrderAt < $now)')]
    public static function propertyBroken(CustomerContext $context, \DateTimeImmutable $now): bool
    {
        return $context->firstValidatedOrderAt !== null;
    }

    /** @param list<CustomerContext> $contexts */
    #[Requires('count($contexts) <= 3')]
    #[Ensures('$result === null || $result->firstValidatedOrderAt !== null')]
    #[Ensures('implies(count($contexts) === 1 && $contexts[0]->firstValidatedOrderAt !== null, $result !== null)')]
    public static function earliest(array $contexts): ?CustomerContext
    {
        $first = null;
        foreach ($contexts as $context) {
            if ($context->firstValidatedOrderAt === null) {
                continue;
            }
            if ($first === null || $first->firstValidatedOrderAt === null || $context->firstValidatedOrderAt < $first->firstValidatedOrderAt) {
                $first = $context;
            }
        }

        return $first;
    }

    #[Ensures('$result === true')]
    public static function comparedWithANullable(\DateTimeImmutable $a, ?\DateTimeImmutable $b): bool
    {
        return $a < $b;
    }

    #[Ensures('$result === true')]
    public static function looselyComparedWithANullable(\DateTimeImmutable $a, ?\DateTimeImmutable $b): bool
    {
        return $a == $b;
    }

    #[Ensures('$result === true')]
    public static function comparedWithAnInt(\DateTimeImmutable $a, int $b): bool
    {
        return $a < $b;
    }

    #[Ensures('$result === true')]
    public static function comparedWithAnotherObject(\DateTimeImmutable $a, CustomerContext $b): bool
    {
        return $a == $b;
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

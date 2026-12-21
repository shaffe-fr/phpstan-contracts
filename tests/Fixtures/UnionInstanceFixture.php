<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * `$x instanceof C` on a union of data classes, a nullable union and a nullable data class, in
 * conditions, `match (true)` and contracts, and unions carried by called methods and properties.
 */
final class UnionInstanceFixture
{
    #[Ensures('$result >= 0.0')]
    #[Requires('$mass instanceof Kg ? $mass->value >= 0.0 : true')]
    #[Requires('$mass instanceof Lb ? $mass->value >= 0.0 : true')]
    public static function inKilograms(Kg|Lb $mass): float
    {
        if ($mass instanceof Kg) {
            return $mass->value;
        }
        return $mass->value * 0.5;
    }

    #[Pure]
    public static function aPropertyOfAUnionNeedsTheClassFirst(Kg|Lb $mass): float
    {
        return $mass->value;
    }

    #[Pure]
    public static function aFalseCheckLeavesTheOtherMember(Kg|Lb $mass): float
    {
        if (!$mass instanceof Kg) {
            return $mass->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aTernaryNarrows(Kg|Lb $mass): float
    {
        return $mass instanceof Lb ? $mass->value : 1.0;
    }

    #[Pure]
    public static function aConjunctionNarrowsItsRightOperand(Kg|Lb $mass): bool
    {
        return $mass instanceof Kg && $mass->value > 1.0;
    }

    #[Pure]
    public static function aDisjunctionNarrowsItsRightOperand(Kg|Lb $mass): bool
    {
        return $mass instanceof Kg || $mass->value > 1.0;
    }

    #[Ensures('is_float($result)')]
    public static function matchOnTheClass(Kg|Lb $mass): float
    {
        return match (true) {
            $mass instanceof Kg => $mass->value,
            $mass instanceof Lb => $mass->value,
        };
    }

    #[Pure]
    public static function matchOnTheClassNeedsEveryMember(Kg|Lb|Oz $mass): float
    {
        return match (true) {
            $mass instanceof Kg => $mass->value,
            $mass instanceof Lb => $mass->value,
        };
    }

    #[Ensures('$result instanceof Kg')]
    public static function aContractAsksTheClass(float $value): Kg|Lb
    {
        return new Kg($value);
    }

    #[Ensures('$result instanceof Lb')]
    public static function aContractAsksTheClassAndFails(float $value): Kg|Lb
    {
        return new Kg($value);
    }

    #[Requires('!is_nan($value)')]
    #[Ensures('implies($result instanceof Kg, $result->value === $value)')]
    public static function aContractNarrowsItsOwnConsequence(float $value, bool $metric): Kg|Lb
    {
        if ($metric) {
            return new Kg($value);
        }
        return new Lb($value);
    }

    #[Ensures('$result === ($mass instanceof Kg)')]
    public static function aCheckIsABool(Kg|Lb $mass): bool
    {
        return $mass instanceof Kg;
    }

    #[Pure]
    public static function anInterfaceBothMembersImplement(Kg|Lb $mass): bool
    {
        return $mass instanceof Measure;
    }

    #[Ensures('$result === true')]
    public static function anInterfaceBothMembersImplementIsAlwaysTrue(Kg|Lb $mass): bool
    {
        return $mass instanceof Measure;
    }

    #[Ensures('$result === ($mass instanceof Measure)')]
    public static function anInterfaceOneMemberImplements(Kg|Oz|int $mass): bool
    {
        return $mass instanceof Measure;
    }

    #[Pure]
    public static function theEnumMemberOfAUnion(Suit|Kg $x): bool
    {
        return $x instanceof Suit;
    }

    #[Pure]
    public static function aNullableUnionIsNotNullWhenAnInstance(Kg|Lb|null $mass): bool
    {
        return $mass instanceof Kg;
    }

    #[Ensures('$result === ($mass !== null)')]
    public static function aNullableUnionOfTwoInstances(Kg|Lb|null $mass): bool
    {
        return $mass instanceof Measure;
    }

    #[Ensures('$result === ($mass !== null)')]
    public static function aNullableUnionIsNotAlwaysAnInstanceOfOneClass(Kg|Lb|null $mass): bool
    {
        return $mass instanceof Kg;
    }

    #[Pure]
    public static function aNullableUnionNarrowsWhenAnInstance(Kg|Lb|null $mass): float
    {
        if ($mass instanceof Kg) {
            return $mass->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aNullableUnionKeepsTheNullWhenNotAnInstance(Kg|Lb|null $mass): float
    {
        if (!$mass instanceof Kg) {
            return $mass === null ? 0.0 : $mass->value;
        }
        return $mass->value;
    }

    #[Pure]
    public static function aNullableUnionKeepsTheNullAndCannotBeRead(Kg|Lb|null $mass): float
    {
        if (!$mass instanceof Kg) {
            return $mass->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aNullableDataClass(?Kg $mass): float
    {
        if ($mass instanceof Kg) {
            return $mass->value;
        }
        return 0.0;
    }

    #[Ensures('$result === ($mass !== null)')]
    public static function aNullableDataClassIsAnInstanceWhenNotNull(?Kg $mass): bool
    {
        return $mass instanceof Kg;
    }

    #[Pure]
    public static function aNullableDataClassAgainstAnotherClass(?Kg $mass): bool
    {
        return $mass instanceof Lb;
    }

    #[Pure]
    public static function aNullableUnionOfOneClassAndAScalar(Kg|int|null $x): int
    {
        if ($x instanceof Kg) {
            return 1;
        }
        return $x ?? 0;
    }

    #[Pure]
    public static function theOtherMembersStayAfterTheCheck(Kg|int $x): int
    {
        if ($x instanceof Kg) {
            return 0;
        }
        return $x;
    }

    #[Pure]
    public static function theOtherMembersCannotBeReadBeforeTheCheck(Kg|int $x): int
    {
        return $x + 1;
    }

    #[Pure]
    public static function aMemberThatIsNotFinal(Open|Kg $x): bool
    {
        return $x instanceof Measure;
    }

    #[Pure]
    public static function aMemberThatIsNotFinalCheckedWithItsOwnClass(Open|Kg $x): bool
    {
        return $x instanceof Open;
    }

    #[Pure]
    public static function aMemberThatIsNotFinalAgainstAnotherMember(Open|Kg $x): bool
    {
        return $x instanceof Kg;
    }

    #[Pure]
    public static function aMemberThatIsNotFinalAgainstASubclass(Open|Kg $x): bool
    {
        return $x instanceof OpenChild;
    }

    #[Pure]
    public static function aMemberThatIsNotFinalAgainstAnInterfaceItDoesNotImplement(Open|Kg $x): bool
    {
        return $x instanceof Heavy;
    }

    #[Pure]
    public static function aFinalMemberAgainstAnInterfaceItDoesNotImplement(Oz|Kg $x): bool
    {
        return $x instanceof Measure;
    }

    #[Pure]
    public static function aClassThatIsNotAMember(Kg|Lb $mass): bool
    {
        return $mass instanceof Oz;
    }

    #[Pure]
    public static function aScalarUnionHasNoClass(int|string $x): bool
    {
        return $x instanceof Kg;
    }

    #[Pure]
    public static function aPlainDataClass(Kg $mass): bool
    {
        return $mass instanceof Kg;
    }

    #[Pure]
    public static function aPlainInt(int $x): bool
    {
        return $x instanceof Kg;
    }

    #[Pure]
    public static function aDynamicClass(Kg|Lb $mass, string $class): bool
    {
        return $mass instanceof $class;
    }

    #[Pure]
    public static function anUnknownClass(Kg|Lb $mass): bool
    {
        return $mass instanceof Missing;
    }

    #[Pure]
    public static function selfIsTheDeclaringClass(Kg|Lb $mass): bool
    {
        return $mass instanceof self;
    }

    /* Calls and properties that carry unions. */

    #[Ensures('$result >= 0.0')]
    #[Requires('$mass instanceof Kg ? $mass->value >= 0.0 : true')]
    #[Requires('$mass instanceof Lb ? $mass->value >= 0.0 : true')]
    public static function aCallTakesAUnion(Kg|Lb $mass): float
    {
        return self::toKilograms($mass);
    }

    #[Ensures('$result instanceof Kg')]
    public static function aCallReturnsAUnion(float $value): Kg|Lb
    {
        return self::heavy($value);
    }

    #[Ensures('$result instanceof Lb')]
    public static function aCallReturnsAUnionAndTheContractFails(float $value): Kg|Lb
    {
        return self::heavy($value);
    }

    #[Pure]
    public static function aCallReturnsAUnionThatIsNarrowed(float $value): float
    {
        $mass = self::heavy($value);
        if ($mass instanceof Kg) {
            return $mass->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aCallArgumentOfAWiderUnion(Kg $mass): float
    {
        return self::toKilograms($mass);
    }

    #[Pure]
    public static function aCallArgumentOfAnotherClass(Oz $mass): float
    {
        return self::toKilograms($mass);
    }

    #[Pure]
    public static function aPropertyHoldsAUnion(Weighing $weighing): float
    {
        if ($weighing->mass instanceof Kg) {
            return $weighing->mass->value;
        }
        return $weighing->mass->value * 0.5;
    }

    #[Ensures('$result instanceof Kg')]
    public static function aPropertyBuiltFromAUnion(float $value): Kg|Lb
    {
        return (new Weighing(new Kg($value), null))->mass;
    }

    #[Requires('!is_nan($value)')]
    #[Ensures('$result === $value')]
    public static function aPropertyBuiltAndNarrowed(float $value): float
    {
        $mass = (new Weighing(new Kg($value), null))->mass;
        if ($mass instanceof Kg) {
            return $mass->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aPropertyThatIsNotNarrowedByAnotherPath(Weighing $weighing, Weighing $other): float
    {
        if ($weighing->mass instanceof Kg) {
            return $other->mass->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aPropertyOfANullableUnion(Weighing $weighing): float
    {
        if ($weighing->extra instanceof Kg) {
            return $weighing->extra->value;
        }
        return 0.0;
    }

    #[Pure]
    public static function aPropertyWithAFloatOrString(Labelled $labelled): float
    {
        return is_float($labelled->value) ? $labelled->value : 0.0;
    }

    private static function toKilograms(Kg|Lb $mass): float
    {
        if ($mass instanceof Kg) {
            return $mass->value;
        }
        return $mass->value * 0.5;
    }

    private static function heavy(float $value): Kg|Lb
    {
        return new Kg($value);
    }

    /**
     * PHP compares the objects of two lists by identity, so two lists of distinct objects are never identical.
     *
     * @param list<Kg|int> $a
     * @param list<Kg|int> $b
     */
    #[Ensures('$result === false')]
    public static function listsOfAUnionWithAnObjectMember(array $a, array $b): bool
    {
        return $a === $b;
    }

    /**
     * @param list<Kg|int> $items
     */
    #[Ensures('$result === false')]
    public static function inArrayOfAUnionWithAnObjectMember(array $items, Kg|int $needle): bool
    {
        return in_array($needle, $items, true);
    }
}

interface Measure
{
}

interface Heavy
{
}

final readonly class Kg implements Measure
{
    public function __construct(public float $value)
    {
    }
}

final readonly class Lb implements Measure
{
    public function __construct(public float $value)
    {
    }
}

final readonly class Oz
{
    public function __construct(public float $value)
    {
    }
}

readonly class Open implements Measure
{
    final public function __construct(public float $value)
    {
    }
}

final readonly class OpenChild extends Open
{
}

final readonly class Weighing
{
    public function __construct(public Kg|Lb $mass, public Kg|Lb|null $extra = null)
    {
    }
}

final readonly class Labelled
{
    public function __construct(public float|string $value)
    {
    }
}

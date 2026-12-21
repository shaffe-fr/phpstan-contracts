<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

use PhpstanContracts\Attribute\Ensures;

/**
 * Enums that implement an interface extending UnitEnum or BackedEnum, declared in other files.
 * The interface gets cases(), from() and tryFrom() from UnitEnum and BackedEnum, which is the built-in method itself.
 */
final class EnumInterfaceProbe
{
    #[Ensures('$result === ($status === Status::Paid)')]
    public static function isPaid(Status $status): bool
    {
        return $status === Status::Paid;
    }

    #[Ensures('$result === ($status === Status::Pending)')]
    public static function isPaidBroken(Status $status): bool
    {
        return $status === Status::Paid;
    }

    #[Ensures('$result === ($priority === Priority::High)')]
    public static function isHigh(Priority $priority): bool
    {
        return Priority::from(2) === $priority;
    }

    #[Ensures('$result === ($shape === Shape::Round)')]
    public static function isRound(Shape $shape): bool
    {
        return $shape === Shape::Round;
    }

    #[Ensures('$result === ($size === Size::Small)')]
    public static function isSmall(Size $size): bool
    {
        return $size === Size::Small;
    }

    #[Ensures('$result === ($grade === Grade::Pass)')]
    public static function passes(Grade $grade): bool
    {
        return $grade === Grade::Pass;
    }

    #[Ensures('$result === ($mark === Mark::Good)')]
    public static function isGood(Mark $mark): bool
    {
        return $mark === Mark::Good;
    }

    #[Ensures('$result === ($e === OwnCases::A)')]
    public static function ownCases(OwnCases $e): bool
    {
        return $e === OwnCases::A;
    }

    #[Ensures('$result === ($e === OwnFrom::A)')]
    public static function ownFrom(OwnFrom $e): bool
    {
        return $e === OwnFrom::A;
    }

    #[Ensures('$result === ($e === MissingFrom::A)')]
    public static function missingFrom(MissingFrom $e): bool
    {
        return $e === MissingFrom::A;
    }

    #[Ensures('$result === ($e === MissingTitle::A)')]
    public static function missingTitle(MissingTitle $e): bool
    {
        return $e === MissingTitle::A;
    }

    #[Ensures('$result === ($e === OwnCasesThroughInterface::A)')]
    public static function ownCasesThroughInterface(OwnCasesThroughInterface $e): bool
    {
        return $e === OwnCasesThroughInterface::A;
    }

    #[Ensures('$result === ($e === TitledByTrait::A)')]
    public static function titledByTrait(TitledByTrait $e): bool
    {
        return $e === TitledByTrait::A;
    }
}
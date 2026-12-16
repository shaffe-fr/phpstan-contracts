<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

final class PdcValues
{
    public const MAX = 10;

    public const array T = ['a' => 1, 'b' => 2];

    /** PHP numbers the second key -4; PHPStan folds it to 0. */
    public const array NEG = [-5 => 'a', 'b'];

    /** PHP stores 5.0; PHPStan folds the initializer to the int 5. */
    public const float W = 5;

    /** 5.0 + 1 is the float 6.0 in PHP; PHPStan folds 6. */
    public const SUM = self::W + 1;

    public const BAD = 1 % 0;
}

enum PdcLevel: int
{
    case Low = 1;
    case High = 2;
}

/** The value of Printed depends on the precision ini setting, which PHPStan folds with its own. */
enum PdcPrinted: string
{
    case Printed = 'v' . 1.5;
    case None = '';
}

final readonly class PdcBox
{
    /**
     * @param key-of<PdcValues::NEG> $k
     */
    public function __construct(public int $k)
    {
    }
}

/**
 * PHPDoc types that read constants: accepted when the extension evaluates every constant the type reads
 * and PHPStan's own fold of it is exactly that value, refused otherwise.
 */
final class PhpDocConstants
{
    /**
     * @param int<0, PdcValues::MAX> $x
     */
    #[Ensures('$result <= 10')]
    public static function boundedByAConstant(int $x): int
    {
        return $x;
    }

    /**
     * @param key-of<PdcValues::T> $k
     */
    #[Ensures('$result === "a" || $result === "b"')]
    public static function keyOfATable(string $k): string
    {
        return $k;
    }

    /**
     * @param value-of<PdcLevel> $v
     */
    #[Ensures('$result === 1 || $result === 2')]
    public static function valueOfAnEnum(int $v): int
    {
        return $v;
    }

    /**
     * @param key-of<PdcValues::NEG> $k
     */
    #[Ensures('$result === -5 || $result === -4')]
    public static function keyOfATableWithANegativeKey(int $k): int
    {
        return $k;
    }

    /**
     * @param PdcValues::W $w
     */
    #[Pure]
    public static function constantWidenedToAFloat(float $w): float
    {
        return $w;
    }

    /**
     * @param int<0, PdcValues::SUM> $x
     */
    #[Ensures('$result <= 6')]
    public static function boundWidenedInAnInitializer(int $x): int
    {
        return $x;
    }

    /**
     * @param int<0, PdcValues::BAD> $x
     */
    #[Pure]
    public static function boundThatPhpCannotEvaluate(int $x): int
    {
        return $x;
    }

    /**
     * @param int<0, \ReflectionMethod::IS_FINAL> $x
     */
    #[Ensures('$result === true')]
    public static function boundByAConstantOfABuiltInClass(int $x): bool
    {
        return $x <= 32;
    }

    /**
     * @param value-of<PdcPrinted> $v
     */
    #[Pure]
    public static function valueOfAnEnumTheExtensionCannotEvaluate(string $v): string
    {
        return $v;
    }

    #[Pure]
    public static function propertyOfADataClass(PdcBox $box): int
    {
        return $box->k;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;

/**
 * Built-in constants that a verified method or a contract cannot read directly: those whose value depends
 * on more than the system, and the fixed ones that are read through a class constant.
 */
final class BuiltinReads
{
    private const PI = M_PI;
    private const INT_SIZE = PHP_INT_SIZE;
    private const M_1_PI = M_1_PI;

    #[Ensures('strlen($result) >= 1')]
    public static function nameOfTheSystemOfTheBuild(): string
    {
        return PHP_OS;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function howPhpIsStarted(): string
    {
        return PHP_SAPI;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function versionOfPhp(): string
    {
        return PHP_VERSION;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function directoryOfTheBinaries(): string
    {
        return PHP_BINDIR;
    }

    #[Ensures('$result >= 0')]
    public static function anotherConstantOfPhp(): int
    {
        return E_ERROR;
    }

    #[Ensures('$result >= 0')]
    public static function anotherConstantOfPhpInAnInitializer(): int
    {
        return ErrorLevel::ERROR;
    }

    #[Ensures('$result > 3.0')]
    public static function pi(): float
    {
        return M_PI;
    }

    #[Ensures('$result === 8')]
    public static function intSize(): int
    {
        return PHP_INT_SIZE;
    }

    #[Ensures('$result > 0.0')]
    public static function oneOverPi(): float
    {
        return M_1_PI;
    }

    #[Ensures('$result < M_PI')]
    public static function belowPi(): float
    {
        return 3.0;
    }

    #[Ensures('$result > 3.0')]
    public static function piThroughAClassConstant(): float
    {
        return self::PI;
    }

    #[Ensures('$result < self::PI')]
    public static function belowPiThroughAClassConstant(): float
    {
        return 3.0;
    }

    #[Ensures('$result === 8')]
    public static function intSizeThroughAClassConstant(): int
    {
        return self::INT_SIZE;
    }

    #[Ensures('$result > 0.0')]
    public static function oneOverPiThroughAClassConstant(): float
    {
        return self::M_1_PI;
    }

    #[Ensures('$result === 7')]
    public static function globalConstantOfTheProject(): int
    {
        return \PhpstanContracts\Tests\Fixtures\SEVEN;
    }
}

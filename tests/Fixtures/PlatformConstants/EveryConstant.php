<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;

/** One method for each constant whose value depends on the system, each returning it. */
final class EveryConstant
{
    #[Ensures('strlen($result) >= 1')]
    public static function lineBreak(): string
    {
        return PHP_EOL;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function directorySeparator(): string
    {
        return DIRECTORY_SEPARATOR;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function pathSeparator(): string
    {
        return PATH_SEPARATOR;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function systemFamily(): string
    {
        return PHP_OS_FAMILY;
    }

    #[Ensures('strlen($result) >= 1')]
    public static function libraryExtension(): string
    {
        return PHP_SHLIB_SUFFIX;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformFolds;

/**
 * Constants whose value depends on the platform, which PHPStan folds to the union of the values of every
 * system.
 */
final class FoldTable
{
    public const SEP = DIRECTORY_SEPARATOR;
    public const EOL = PHP_EOL;
    public const T = [PHP_OS_FAMILY => 1, 'x' => 2];
    public const T2 = [PHP_OS_FAMILY => 1, 'Linux' => 2];
    public const T3 = ['Linux' => 2, PHP_OS_FAMILY => 1];
    public const T4 = [PHP_OS_FAMILY => 1, PHP_OS_FAMILY . 'x' => 2];
    public const T5 = [DIRECTORY_SEPARATOR => 1, '/' => 2];
    public const MAX = PHP_OS_FAMILY === 'Windows' ? 10 : 20;
    public const F = PHP_OS_FAMILY === 'Windows' ? 1.0 : -0.0;
    public const L = PHP_OS_FAMILY === 'Windows' ? [1] : [2, 3];
    public const SEP2 = PHP_OS_FAMILY === 'Windows' ? DIRECTORY_SEPARATOR : PATH_SEPARATOR;
}

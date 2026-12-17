<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

/** Constants whose value is the one of the system the code runs on. */
final class Paths
{
    public const SEP = DIRECTORY_SEPARATOR;

    public const ROOT = DIRECTORY_SEPARATOR . 'tmp';

    public const string LIST_SEPARATOR = PATH_SEPARATOR;

    public const EXTENSION = 'ext.' . PHP_SHLIB_SUFFIX;
}

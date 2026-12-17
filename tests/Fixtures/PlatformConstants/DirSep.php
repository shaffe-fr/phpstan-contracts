<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

/**
 * One case only: PHPStan fails with an internal error on value-of<> of an enum with two cases whose values
 * are unions of the values of every system.
 */
enum DirSep: string
{
    case Dir = DIRECTORY_SEPARATOR;
}

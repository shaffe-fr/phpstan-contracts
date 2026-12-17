<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

/** W does not fit its type on Windows, so a read of any constant of this file is refused there. */
final class WindowsOnlyType
{
    public const int W = PHP_OS_FAMILY === 'Windows' ? 'a' : 1;

    public const A = 2;
}

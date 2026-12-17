<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/** Methods analysed with contracts.platforms.windows set to false, so for Linux and macOS only. */
final class WithoutWindows
{
    #[Ensures('strlen($result) === strlen($line) + 2')]
    public static function appendsTwoBytes(string $line): string
    {
        return $line . PHP_EOL;
    }

    #[Requires('PHP_OS_FAMILY === "Windows"')]
    #[Ensures('$result === 1')]
    public static function runsOnWindowsOnly(): int
    {
        return 1;
    }

    #[Requires('PHP_OS_FAMILY === "Linux"')]
    #[Requires('PHP_OS_FAMILY === "Darwin"')]
    #[Ensures('$result === 1')]
    public static function runsOnLinuxAndOnMacosAtOnce(): int
    {
        return 1;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/** Methods that compare PHP_OS_FAMILY: 'Linux', 'Darwin' or 'Windows', one value per system. */
final class Systems
{
    #[Ensures('$result === true')]
    public static function isNotMacos(): bool
    {
        return PHP_OS_FAMILY !== 'Darwin';
    }

    #[Ensures('$result === true')]
    public static function isAKnownSystem(): bool
    {
        return in_array(PHP_OS_FAMILY, ['Linux', 'Darwin', 'Windows'], true);
    }

    #[Requires('PHP_OS_FAMILY !== "Darwin"')]
    #[Ensures('$result === true')]
    public static function neverCalledOnMacos(): bool
    {
        return PHP_OS_FAMILY !== 'Darwin';
    }

    #[Ensures('$result === true')]
    public static function callsTheMethodThatMacosExcludes(): bool
    {
        return self::neverCalledOnMacos();
    }

    #[Requires('$eol === PHP_EOL')]
    #[Requires('strlen($eol) === 1')]
    #[Ensures('$result === 1')]
    public static function takesAOneByteLineBreak(string $eol): int
    {
        return strlen($eol);
    }

    #[Requires('PHP_OS_FAMILY === "Linux"')]
    #[Requires('PHP_OS_FAMILY === "Windows"')]
    #[Ensures('$result === 1')]
    public static function onTwoSystemsAtOnce(): int
    {
        return 1;
    }
}

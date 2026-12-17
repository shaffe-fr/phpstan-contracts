<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/** The examples of docs/writing-contracts.md for PHP_OS_FAMILY: a match over the systems, and a method that one system cannot call. */
final class SystemChecks
{
    #[Ensures('$result === 1')]
    public static function matchesEverySystem(): int
    {
        return match (PHP_OS_FAMILY) {
            'Linux' => 1,
            'Darwin' => 1,
            'Windows' => 1,
        };
    }

    #[Ensures('$result === 1')]
    public static function forgetsMacos(): int
    {
        return match (PHP_OS_FAMILY) {
            'Linux' => 1,
            'Windows' => 1,
        };
    }

    #[Requires('PHP_OS_FAMILY !== "Darwin"')]
    #[Ensures('$result === true')]
    public static function callsItWhereMacosIsExcluded(): bool
    {
        return Systems::neverCalledOnMacos();
    }
}

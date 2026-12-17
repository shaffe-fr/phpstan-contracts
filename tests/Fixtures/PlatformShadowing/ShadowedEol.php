<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformShadowing;

use PhpstanContracts\Attribute\Ensures;

/*
 * In this namespace, an unqualified PHP_EOL or PHP_OS reads the constant below, not the built-in one.
 */
const PHP_EOL = 'x';

const PHP_OS = 'y';

final class ShadowedEol
{
    public const SHADOWED = PHP_EOL;

    public const BUILT_IN = \PHP_EOL;

    #[Ensures('$result === 1')]
    public static function readsTheConstantOfTheNamespace(): int
    {
        return self::SHADOWED === 'x' ? 1 : 0;
    }

    #[Ensures('$result === 1')]
    public static function readsTheBuiltInConstant(): int
    {
        return self::BUILT_IN === "\n" || self::BUILT_IN === "\r\n" ? 1 : 0;
    }

    #[Ensures('$result === "x"')]
    public static function readsTheConstantOfTheNamespaceInABody(): string
    {
        return PHP_EOL;
    }

    #[Ensures('$result === "\n" || $result === "\r\n"')]
    public static function readsTheBuiltInConstantInABody(): string
    {
        return \PHP_EOL;
    }

    #[Ensures('$result === "y"')]
    public static function readsTheSystemNameOfTheNamespaceInABody(): string
    {
        return PHP_OS;
    }
}

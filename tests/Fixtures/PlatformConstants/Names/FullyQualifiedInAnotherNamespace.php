<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants\Names;

use PhpstanContracts\Attribute\Ensures;

/** PHP reads the constant PHP_EOL of the namespace Nope, which does not exist. */
final class FullyQualifiedInAnotherNamespace
{
    public const X = \Nope\PHP_EOL;

    #[Ensures('$result === 1')]
    public static function readsTheLineBreak(): int
    {
        return self::X === "\n" || self::X === "\r\n" ? 1 : 0;
    }
}

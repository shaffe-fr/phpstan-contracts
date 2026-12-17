<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants\Names;

use PhpstanContracts\Attribute\Ensures;

use const Other\PHP_EOL;

/** PHP reads the imported constant Other\PHP_EOL, which does not exist. */
final class ImportedFromAnotherNamespace
{
    public const X = PHP_EOL;

    #[Ensures('$result === 1')]
    public static function readsTheLineBreak(): int
    {
        return self::X === "\n" || self::X === "\r\n" ? 1 : 0;
    }
}

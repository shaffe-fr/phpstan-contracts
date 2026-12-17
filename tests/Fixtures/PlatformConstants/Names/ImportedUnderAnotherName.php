<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants\Names;

use PhpstanContracts\Attribute\Ensures;

use const PHP_EOL as EOL;

/** PHP reads the built-in PHP_EOL, imported under another name. */
final class ImportedUnderAnotherName
{
    public const X = EOL;

    #[Ensures('$result === 1')]
    public static function readsTheLineBreak(): int
    {
        return self::X === "\n" || self::X === "\r\n" ? 1 : 0;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;

/** Methods that read PHP_EOL in their body: "\n" on Linux and macOS, "\r\n" on Windows. */
final class LineBreaks
{
    #[Ensures('strlen($result) >= strlen($line) + 1')]
    public static function appendsALineBreak(string $line): string
    {
        return $line . PHP_EOL;
    }

    #[Ensures('strlen($result) === strlen($line) + 1')]
    public static function appendsOneByte(string $line): string
    {
        return $line . PHP_EOL;
    }

    #[Ensures('strlen($result) === 1')]
    public static function endsAWord(): string
    {
        return 'ab' . PHP_EOL;
    }

    #[Ensures('$result === "\n" || $result === "\r\n"')]
    public static function fullyQualified(): string
    {
        return \PHP_EOL;
    }
}

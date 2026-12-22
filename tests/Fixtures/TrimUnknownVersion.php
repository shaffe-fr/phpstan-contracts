<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * Analysed for PHP 8.3 to 8.6 (tests/config/php83-to-86.neon): from 8.6 on, trim() also strips the form feed.
 */
final class TrimUnknownVersion
{
    #[Pure]
    public static function defaultCharacters(string $text): string
    {
        return trim($text);
    }

    #[Ensures('!str_starts_with($result, " ")')]
    public static function writtenCharacters(string $text): string
    {
        return trim($text, " \n\r\t\v\0");
    }
}

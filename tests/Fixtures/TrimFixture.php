<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * Analysed for PHP 8.5 (tests/config/php85.neon), whose trim() does not strip the form feed.
 */
final class TrimFixture
{
    public function __construct(public readonly string $label)
    {
    }

    #[Ensures('$result === trim($this->label)')]
    public function trimsAProperty(): string
    {
        return trim($this->label);
    }

    #[Ensures('strlen($result) <= strlen($text)')]
    #[Ensures('str_contains($text, $result)')]
    #[Ensures('!str_starts_with($result, " ") && !str_ends_with($result, " ")')]
    public static function trimmed(string $text): string
    {
        return trim($text);
    }

    #[Ensures('$result === (trim($name) !== "")')]
    #[Ensures('implies($result, $name !== "")')]
    public static function hasAName(string $name): bool
    {
        $trimmed = trim($name);

        return $trimmed !== '';
    }

    #[Ensures('implies($result, trim($name) !== "")')]
    public static function hasANameBroken(string $name): bool
    {
        return $name !== '';
    }

    #[Ensures('$result === "a b"')]
    public static function everyDefaultCharacter(): string
    {
        return trim(" \n\r\t\v\0a b\0\v\t\r\n ");
    }

    #[Ensures('$result === "\fa"')]
    public static function theFormFeedIsKept(): string
    {
        return trim(" \fa ");
    }

    #[Ensures('$result === "a/b"')]
    public static function chosenCharacters(): string
    {
        return trim('/a/b//', '/');
    }

    #[Ensures('$result === $path')]
    public static function noCharacter(string $path): string
    {
        return trim($path, '');
    }

    #[Ensures('$result === $text')]
    public static function changesNothingBroken(string $text): string
    {
        return trim($text);
    }

    #[Pure]
    public static function aRange(string $text): string
    {
        return trim($text, 'a..z');
    }

    #[Pure]
    public static function variableCharacters(string $text, string $characters): string
    {
        return trim($text, $characters);
    }

    #[Pure]
    public static function anIntIsNotAString(int $n): string
    {
        return trim($n);
    }
}

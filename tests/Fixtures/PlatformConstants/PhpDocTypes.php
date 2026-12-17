<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

use PhpstanContracts\Attribute\Ensures;

/**
 * PHPDoc types that read a constant whose value depends on the system. PHPStan reads such a type as the
 * union of the values of every system, which holds on each of them.
 */
final class PhpDocTypes
{
    public const SEP = DIRECTORY_SEPARATOR;
    public const SEP2 = PHP_OS_FAMILY === 'Windows' ? DIRECTORY_SEPARATOR : PATH_SEPARATOR;
    public const T = [PHP_OS_FAMILY => 1, 'x' => 2];
    public const T5 = [DIRECTORY_SEPARATOR => 1, '/' => 2];

    /** @param self::SEP $sep */
    #[Ensures('$result === 1')]
    public static function takesTheSeparator(string $sep): int
    {
        return $sep === '/' || $sep === '\\' ? 1 : 0;
    }

    /** @return self::SEP */
    #[Ensures('strlen($result) === 1')]
    public static function returnsTheSeparator(): string
    {
        return DIRECTORY_SEPARATOR;
    }

    /** @return self::SEP */
    #[Ensures('strlen($result) >= 1')]
    public static function returnsASlashOrAnotherString(bool $b): string
    {
        return $b ? '/' : 'x';
    }

    /** @return self::SEP */
    #[Ensures('strlen($result) >= 1')]
    public static function returnsTheSeparatorOrAnotherString(bool $b): string
    {
        return $b ? DIRECTORY_SEPARATOR : 'x';
    }

    /** @return self::SEP */
    #[Ensures('$result === "\\\\"')]
    public static function returnsABackslash(): string
    {
        return '\\';
    }

    /** @param value-of<DirSep> $v */
    #[Ensures('$result === 1')]
    public static function takesAValueOfTheEnum(string $v): int
    {
        return strlen($v);
    }

    /** @param key-of<self::T> $k */
    #[Ensures('strlen($result) >= 1')]
    public static function takesAKeyOfTheTable(string $k): string
    {
        return $k;
    }

    /** @param PHP_EOL $eol */
    #[Ensures('$result === 1')]
    public static function takesALineBreak(string $eol): int
    {
        return $eol === "\n" || $eol === "\r\n" ? 1 : 0;
    }

    /** @param self::SEP2 $s */
    #[Ensures('strlen($result) === 1')]
    public static function takesASeparatorThatDependsOnTheSystem(string $s): string
    {
        return $s;
    }

    /** @param self::T $t */
    #[Ensures('$result === 1')]
    public static function takesTheTable(array $t): int
    {
        return 1;
    }

    /** @param key-of<self::T5> $k */
    #[Ensures('strlen($result) === 1')]
    public static function takesAKeyThatPhpstanOrdersOtherwise(string $k): string
    {
        return $k;
    }

    /** @param '/'|'\\' $k */
    #[Ensures('strlen($result) === 1')]
    public static function takesAKeyWrittenWithLiterals(string $k): string
    {
        return $k;
    }
}

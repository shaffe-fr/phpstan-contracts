<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Newline;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\OsTable;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Paths;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Sep;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\WindowsOnlyType;

/**
 * Methods that read, through class constants, the constants whose value depends on the system the code runs
 * on: each method is proven once for each system that gives it another value. The classes they read are in
 * files of their own (tests/Fixtures/PlatformConstants/), since some of them PHP cannot load on every system.
 */
final class PlatformConstants
{
    #[Ensures('strlen($result) === 1')]
    public static function separator(): string
    {
        return Paths::SEP;
    }

    #[Ensures('strlen($result) === 4')]
    public static function root(): string
    {
        return Paths::ROOT;
    }

    #[Ensures('$result === "/tmp"')]
    public static function rootOfAUnixSystem(): string
    {
        return Paths::ROOT;
    }

    #[Ensures('$result === ":" || $result === ";"')]
    public static function listSeparator(): string
    {
        return Paths::LIST_SEPARATOR;
    }

    #[Ensures('$result === "ext.so" || $result === "ext.dll"')]
    public static function extension(): string
    {
        return Paths::EXTENSION;
    }

    #[Ensures('$result === "linux"')]
    public static function labelOfLinux(): string
    {
        return OsTable::LABELS['Linux'];
    }

    #[Ensures('$result === 2')]
    public static function entriesOfTheTable(): int
    {
        return count(OsTable::LABELS);
    }

    #[Ensures('$result === Sep::Dir')]
    public static function caseOfTheSeparator(): Sep
    {
        return Sep::from(Paths::SEP);
    }

    #[Ensures('strlen($result) === 1')]
    public static function valueOfACase(Sep $sep): string
    {
        return $sep->value;
    }

    #[Ensures('$result !== null')]
    public static function lineFeed(): ?Newline
    {
        return Newline::tryFrom("\n");
    }

    #[Ensures('$result === 2')]
    public static function constantNextToAMisfitOnWindows(): int
    {
        return WindowsOnlyType::A;
    }
}

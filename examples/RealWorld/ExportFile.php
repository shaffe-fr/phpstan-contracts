<?php

declare(strict_types=1);

namespace PhpstanContracts\Examples\RealWorld;

use PhpstanContracts\Attribute\Ensures;

final class ExportFile
{
    /**
     * One row of a text export, ended with the line ending of the system that writes the file.
     */
    #[Ensures('str_ends_with($result, PHP_EOL)')]
    #[Ensures('strlen($result) === strlen($row) + strlen(PHP_EOL)')]
    public static function line(string $row): string
    {
        return $row . PHP_EOL;
    }

    /**
     * The usual shortcut: a literal line feed, which is right on Linux and macOS and not on Windows.
     */
    #[Ensures('str_ends_with($result, PHP_EOL)')]
    public static function lineBroken(string $row): string
    {
        return $row . "\n";
    }

    /**
     * The path of a file in a directory, joined with the separator of the system.
     */
    #[Ensures('str_starts_with($result, $directory)')]
    #[Ensures('str_ends_with($result, DIRECTORY_SEPARATOR . $fileName)')]
    public static function path(string $directory, string $fileName): string
    {
        return $directory . DIRECTORY_SEPARATOR . $fileName;
    }
}

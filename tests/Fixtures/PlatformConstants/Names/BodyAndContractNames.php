<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants\Names;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

use const PHP_EOL as EOL;

/**
 * Names read in a body or a contract. Only a name that PHP reads as the built-in constant gets a system's
 * value: this namespace declares no constant, so a name read in it throws an Error.
 */
final class BodyAndContractNames
{
    #[Ensures('strlen($result) >= 1')]
    public static function readsAnotherNamespace(): string
    {
        return \Nope\PHP_EOL;
    }

    #[Ensures('$result === PHP_EOL')]
    public static function readsTheImport(): string
    {
        return EOL;
    }

    #[Ensures('$result === namespace\PHP_EOL')]
    public static function comparesWithARelativeName(): string
    {
        return PHP_EOL;
    }

    #[Requires('namespace\PHP_OS_FAMILY !== "Darwin"')]
    #[Ensures('$result === true')]
    public static function excludesWithARelativeName(): bool
    {
        return PHP_OS_FAMILY !== 'Darwin';
    }

    #[Requires('\PHP_OS_FAMILY !== "Darwin"')]
    #[Ensures('$result === true')]
    public static function excludesWithTheFullyQualifiedName(): bool
    {
        return PHP_OS_FAMILY !== 'Darwin';
    }
}

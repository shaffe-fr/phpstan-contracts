<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\Shadowing;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * In this namespace, an unqualified in_array() calls the function of ShadowedInArray.php, so a precondition
 * that calls it says nothing about the system and excludes none.
 */
final class PlatformInArray
{
    #[Requires('in_array(PHP_OS_FAMILY, ["Linux"], true)')]
    #[Ensures('$result === 1')]
    public static function callsTheFunctionOfTheNamespace(): int
    {
        return 1;
    }

    #[Requires('\in_array(PHP_OS_FAMILY, ["Linux"], true)')]
    #[Ensures('$result === true')]
    public static function callsTheBuiltInFunction(): bool
    {
        return PHP_OS_FAMILY === 'Linux';
    }
}

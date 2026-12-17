<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support;

use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformConstants;

/**
 * The platform of the system that runs the tests, for the tests that compare the extension with the PHP
 * binary of the job. Only test code asks it: the extension never reads the system it runs on.
 */
final class HostPlatform
{
    /**
     * The platform whose PHP_OS_FAMILY is the one of this PHP, or null on a system that is not modelled.
     */
    public static function current(): ?Platform
    {
        foreach (Platform::cases() as $platform) {
            if (PlatformConstants::valueOn('PHP_OS_FAMILY', $platform) === PHP_OS_FAMILY) {
                return $platform;
            }
        }

        return null;
    }
}

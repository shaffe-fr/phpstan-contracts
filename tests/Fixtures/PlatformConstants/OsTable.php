<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

/** A table keyed by the system: on Linux the second key is the first one again, so the table has one entry. */
final class OsTable
{
    public const LABELS = [PHP_OS_FAMILY => 'this system', 'Linux' => 'linux'];
}

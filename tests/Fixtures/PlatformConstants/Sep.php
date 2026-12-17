<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

enum Sep: string
{
    case Dir = DIRECTORY_SEPARATOR;
    case Path = PATH_SEPARATOR;
}

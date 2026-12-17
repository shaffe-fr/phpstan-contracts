<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformFolds;

enum FoldSep: string
{
    case Dir = DIRECTORY_SEPARATOR;
}

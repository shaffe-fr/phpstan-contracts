<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

enum Grade: string implements Listing
{
    case Pass = 'pass';
    case Fail = 'fail';
}

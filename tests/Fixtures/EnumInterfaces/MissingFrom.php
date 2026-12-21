<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** PHP rejects it: Enum MissingFrom must implement 1 abstract method (PureFrom::from). */
enum MissingFrom implements PureFrom
{
    case A;
    case B;
}

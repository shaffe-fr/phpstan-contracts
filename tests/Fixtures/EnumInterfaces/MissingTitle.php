<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** PHP rejects it: Enum MissingTitle must implement 1 abstract method (Titled::title). */
enum MissingTitle implements Titled
{
    case A;
    case B;
}

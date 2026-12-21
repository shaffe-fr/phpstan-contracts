<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** PHP rejects it: Cannot redeclare OwnCases::cases(). */
enum OwnCases
{
    case A;
    case B;

    public static function cases(): array
    {
        return [];
    }
}

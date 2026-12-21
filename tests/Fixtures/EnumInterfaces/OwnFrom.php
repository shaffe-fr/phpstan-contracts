<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** PHP rejects it: Cannot redeclare OwnFrom::from(). */
enum OwnFrom: int
{
    case A = 1;
    case B = 2;

    public static function from(int|string $value): static
    {
        return self::A;
    }
}

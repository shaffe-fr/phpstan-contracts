<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** PHP rejects it: Cannot redeclare OwnCasesThroughInterface::cases(). */
enum OwnCasesThroughInterface implements Named
{
    case A;
    case B;

    public function title(): string
    {
        return $this->name;
    }

    public static function cases(): array
    {
        return [];
    }
}

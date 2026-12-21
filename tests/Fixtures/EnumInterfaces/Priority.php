<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

enum Priority: int implements LabelledTwice
{
    case Low = 1;
    case High = 2;

    public function label(): string
    {
        return $this->name;
    }
}

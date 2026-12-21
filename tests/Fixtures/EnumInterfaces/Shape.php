<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

enum Shape implements Named
{
    case Round;
    case Square;

    public function title(): string
    {
        return $this->name;
    }
}

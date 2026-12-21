<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

enum Size implements NamedTwice
{
    case Small;
    case Large;

    public function title(): string
    {
        return $this->name;
    }
}

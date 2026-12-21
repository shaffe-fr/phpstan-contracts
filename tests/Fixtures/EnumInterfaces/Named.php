<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

interface Named extends \UnitEnum
{
    public function title(): string;
}

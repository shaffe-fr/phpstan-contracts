<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

interface Labelled extends \BackedEnum
{
    public function label(): string;
}

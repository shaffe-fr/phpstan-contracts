<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

enum Status: string implements Labelled
{
    case Paid = 'paid';
    case Pending = 'pending';

    public function label(): string
    {
        return $this->value;
    }
}

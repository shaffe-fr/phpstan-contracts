<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** Declares from(), which a pure enum does not have. */
interface PureFrom extends \UnitEnum
{
    public static function from(int|string $value): static;
}

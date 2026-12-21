<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** Declares from() itself, so PHP checks the signature of the built-in method against it. */
interface Parsing extends \BackedEnum
{
    public static function from(int|string $value): static;
}

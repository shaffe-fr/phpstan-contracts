<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

/** Declares cases() itself, so PHP checks the signature of the built-in method against it. */
interface Listing extends \BackedEnum
{
    public static function cases(): array;
}

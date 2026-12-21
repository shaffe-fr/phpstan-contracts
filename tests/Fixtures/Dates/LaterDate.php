<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\Dates;

/** A user-land subclass of DateTimeImmutable with state of its own, as Carbon has. */
class LaterDate extends \DateTimeImmutable
{
    public static int $endOfTime = 0;

    public int $precision = 0;

    protected ?string $label = null;
}
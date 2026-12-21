<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\Dates;

/** A DTO whose only property is a date. */
final class DateOnly
{
    public function __construct(
        public readonly ?\DateTimeInterface $at,
    ) {
    }
}
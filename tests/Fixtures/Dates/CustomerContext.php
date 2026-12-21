<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\Dates;

/** A DTO whose date is only ever compared with null by the rules. */
final class CustomerContext
{
    public function __construct(
        public readonly ?\DateTimeImmutable $firstValidatedOrderAt,
        /** @var int<0, 1000> */
        public readonly int $orderCount,
    ) {
    }
}
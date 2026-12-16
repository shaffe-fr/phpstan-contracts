<?php

declare(strict_types=1);

namespace CacheProject;

final readonly class Gram implements Weight
{
    public function __construct(public int $value)
    {
    }
}

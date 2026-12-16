<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

trait CeTrait2Users
{
    public const C = self::X + 1;
}

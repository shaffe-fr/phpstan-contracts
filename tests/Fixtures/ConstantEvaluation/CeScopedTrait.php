<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

trait CeScopedTrait
{
    public const int C = self::X + 1;
}

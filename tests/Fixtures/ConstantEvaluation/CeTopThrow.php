<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

throw new \RuntimeException('top');

final class CeTopThrow
{
    public const A = 1;
}

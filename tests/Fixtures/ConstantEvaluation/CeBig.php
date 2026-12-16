<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

final class CeBig
{
    public const float F = 1000000000000000;
    public const string S = 'v' . self::F;
}

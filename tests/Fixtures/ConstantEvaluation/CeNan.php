<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

final class CeNan
{
    public const A = [NAN];
    public const B = self::A === self::A;
}

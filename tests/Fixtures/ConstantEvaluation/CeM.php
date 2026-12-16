<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

final class CeM extends CeMBase
{
    public static function f(): int
    {
        return 1;
    }
}

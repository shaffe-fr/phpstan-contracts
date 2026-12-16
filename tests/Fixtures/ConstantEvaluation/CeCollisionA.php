<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

trait CeCollisionA
{
    public function m(): int
    {
        return 1;
    }
}

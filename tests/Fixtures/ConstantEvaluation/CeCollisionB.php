<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

trait CeCollisionB
{
    public function m(): int
    {
        return 2;
    }
}

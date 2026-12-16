<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

enum CeEi: int
{
    case A = 1;
    case B = CeW::F;
}

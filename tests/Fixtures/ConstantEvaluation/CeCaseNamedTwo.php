<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Like {@see CeCaseNamed}, with a second case whose name no interface constant has. */
enum CeCaseNamedTwo: int implements CeCaseIface
{
    case A = 1;
    case B = 2;
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Its case A has the name of a constant of its interface: PHP keeps the case. */
enum CeCaseNamed: int implements CeCaseIface
{
    case A = 1;
}

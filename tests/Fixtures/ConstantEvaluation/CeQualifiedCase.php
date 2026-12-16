<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP throws an Error when it evaluates the cases: nothing declares Nope\PHP_INT_MAX. */
enum CeQualifiedCase: int
{
    case A = \Nope\PHP_INT_MAX;
    case B = 1;
}

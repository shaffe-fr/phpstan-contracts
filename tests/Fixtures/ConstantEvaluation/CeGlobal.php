<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Runs when PHP includes the file: DivisionByZeroError. */
const CE_GLOBAL = 1 % 0;

final class CeGlobal
{
    public const A = 1;
}

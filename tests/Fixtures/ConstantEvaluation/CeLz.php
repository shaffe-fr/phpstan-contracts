<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Fatal for the whole file when PHP folds B while compiling, that is when CeV was loaded first. */
final class CeLz
{
    public const A = 1;
    public const int B = CeV::STR;
}

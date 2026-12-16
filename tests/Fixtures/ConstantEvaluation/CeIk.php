<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Fatal for the whole file ("Illegal offset type") when CeV was loaded first. */
final class CeIk
{
    public const A = 1;
    public const X = [CeV::ARR => 2];
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** A float-typed constant written as an int: PHP stores 5.0. */
final class CeW
{
    public const float F = CeV::INT;
}

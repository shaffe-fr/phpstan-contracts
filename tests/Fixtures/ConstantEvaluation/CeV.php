<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** The operands that the other fixtures read from another file. */
final class CeV
{
    public const INT = 5;
    public const STR = 'str';
    public const ARR = [1];
    public const NZ = -0.0;
}

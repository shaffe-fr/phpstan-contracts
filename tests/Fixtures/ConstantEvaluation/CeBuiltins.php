<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Built-in constants with the same value on every 64-bit PHP are evaluated; the name of the system PHP was compiled on is not. */
final class CeBuiltins
{
    public const PI = M_PI;
    public const SIZE = PHP_INT_SIZE;
    public const DIG = PHP_FLOAT_DIG;
    public const ROOT = \M_SQRT2 * 2;
    public const OS = PHP_OS;
}

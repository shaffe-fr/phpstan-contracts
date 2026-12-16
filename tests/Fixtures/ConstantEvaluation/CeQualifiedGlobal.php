<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Runs when PHP includes the file: Error, nothing declares Nope\PHP_INT_MAX. */
const CE_QUALIFIED = \Nope\PHP_INT_MAX;

final class CeQualifiedGlobal
{
    public const A = 1;
}

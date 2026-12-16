<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

use const PHP_INT_MAX as BIG;

/** A built-in constant imported under another name is the built-in constant. */
final class CeImportedBuiltin
{
    public const X = BIG;
}

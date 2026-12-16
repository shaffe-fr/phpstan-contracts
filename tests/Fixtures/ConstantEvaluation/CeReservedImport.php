<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeV as int;

/** PHP stops the file while it compiles it: 'int' is a special class name. */
final class CeReservedImport
{
    public const A = 1;
}

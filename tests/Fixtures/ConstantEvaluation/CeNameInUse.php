<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

use const PhpstanContracts\Tests\Fixtures\Other\CE_IN_USE;

/** PHP stops the file while it compiles it: "Cannot declare const ... because the name is already in use". */
const CE_IN_USE = 5;

final class CeNameInUse
{
    public const A = 1;
}

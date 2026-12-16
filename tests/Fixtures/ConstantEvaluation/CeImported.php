<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

use const PhpstanContracts\Tests\Fixtures\ConstantEvaluation\Sub\INF;

/** An imported constant named like a built-in one: PHP reads the imported constant, 1.0. */
final class CeImported
{
    public const X = INF;
}

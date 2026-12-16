<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

/** Analysed by the test, never loaded: PHP stops the whole file while it compiles it ("Cannot use [] for reading"). */
final class ConstantSyntaxAnalysed
{
    public const A = 1;
}

interface ConstantSyntaxAnalysedIface
{
    public const B = [1, 2][];
}

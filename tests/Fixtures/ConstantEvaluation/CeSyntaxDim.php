<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP stops the whole file while it compiles it: "Cannot use [] for reading". */
final class CeSyntaxDim
{
    public const A = 1;
}

final class CeSyntaxDimOther
{
    public const B = [1, 2][] ?? 3;
}

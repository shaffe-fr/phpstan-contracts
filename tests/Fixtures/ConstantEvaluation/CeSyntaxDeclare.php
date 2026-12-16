<?php

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

declare(strict_types=1);

/** PHP stops the whole file while it compiles it: "strict_types declaration must be the very first statement in the script". */
final class CeSyntaxDeclare
{
    public const A = 1;
}

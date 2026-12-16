<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP 8.5 stops the whole file while it compiles it: "Constant expression contains invalid operations". */
final class CeSyntaxPipe
{
    public const A = 1;
    public const B = 1 |> 'abs';
}

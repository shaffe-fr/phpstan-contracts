<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP stops the whole file while it compiles it: "Cannot use unpacking in attribute argument list". */
final class CeSyntaxArguments
{
    public const A = 1;

    #[CeSyntaxTag(...['old'])]
    public static function m(): void
    {
    }
}

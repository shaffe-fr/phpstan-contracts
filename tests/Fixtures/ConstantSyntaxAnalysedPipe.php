<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

/** Analysed by the test, never loaded: PHP 8.5 stops the whole file while it compiles it (the pipe operator). */
final class ConstantSyntaxAnalysedPipe
{
    public const A = 1;

    #[ConstantSyntaxTag(1 |> 'strval')]
    public static function m(): void
    {
    }
}

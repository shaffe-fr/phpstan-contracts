<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

/** Analysed by the test, never loaded: PHP stops the whole file while it compiles it (parent::class without a parent). */
final class ConstantSyntaxAnalysedParent
{
    public const A = 1;

    public static function m(string $p = PARENT::class): string
    {
        return $p;
    }
}

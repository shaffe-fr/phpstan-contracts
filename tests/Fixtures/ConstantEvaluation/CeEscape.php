<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP rejects the escape of the method body with a parse error for the whole file. */
final class CeEscape
{
    public const A = 1;

    public static function text(): string
    {
        return "\u{zz}";
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP folds the literal of the method body while compiling the file and stops on its array key. */
final class CeBody
{
    public const A = 1;

    /**
     * @return array<mixed>
     */
    public static function table(): array
    {
        return [[1] => 2];
    }
}

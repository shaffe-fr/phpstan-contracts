<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP compiles this file: parent::class in a class with a parent and in a trait, a read with a dim. */
final class CeSyntaxFits extends CeOpenBase
{
    public const A = 1;
    public const B = parent::class;
    public const C = [1, 2][1];
}

trait CeSyntaxFitsTrait
{
    public const C = parent::class;
}

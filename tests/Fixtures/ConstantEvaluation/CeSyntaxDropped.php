<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP includes the file: it computes the condition of ?: and drops the branch with parent::class, which it would reject. */
final class CeSyntaxDropped
{
    public const A = 1;
}

final class CeSyntaxDroppedOther
{
    public const B = 1 ?: parent::class;
}

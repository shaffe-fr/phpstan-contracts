<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP stops the whole file while it compiles it: "Cannot use "parent" when current class scope has no parent". */
final class CeSyntaxParent
{
    public const A = 1;
}

interface CeSyntaxParentIface
{
    public const B = parent::class;
}

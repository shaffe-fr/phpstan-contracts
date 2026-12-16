<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** PHP compares the two definitions of X when it composes the class, and they differ: fatal error. */
final class CeTraitConflict
{
    use CeConflictTrait;

    public const A = 1;
    public const X = 1;
}

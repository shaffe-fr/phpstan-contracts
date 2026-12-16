<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** "inherits both ... which is ambiguous": fatal error when PHP links the class. */
final class CeAmbiguous extends CeAmbiguousParent implements CeAmbiguousIface
{
    public const A = 1;
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** m() comes from the parent and from the interface: PHP checks one against the other when it links the class. */
final class CeInheritedVsInterface extends CeOpenBase implements CeMethodIface
{
    public const A = 1;
}

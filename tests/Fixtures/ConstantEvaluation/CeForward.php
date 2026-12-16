<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

final class CeForward
{
    public const A = 1;
}

/** Declared before its parent, which extends a class of another file: "Class not found" unless that class was loaded first. */
final class CeForwardChild extends CeForwardMiddle
{
}

class CeForwardMiddle extends CeOpenBase
{
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP raises "Constant SORT_NATURAL already defined" through the error handler each time it includes the file. */
final class CnBuiltinConstant
{
    public const A = 1;
}

}

namespace {

const SORT_NATURAL = 0;

}

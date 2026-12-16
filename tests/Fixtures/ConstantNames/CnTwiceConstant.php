<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP raises "Constant ... already defined" through the error handler: it compares the namespace in lower case. */
final class CnTwiceConstant
{
    public const A = 1;
}

const CN_TWICE = 1;

}

namespace phpstancontracts\tests\fixtures\constantnames {

const CN_TWICE = 2;

}

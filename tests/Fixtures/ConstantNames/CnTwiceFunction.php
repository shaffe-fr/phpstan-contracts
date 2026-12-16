<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP stops the whole file when it compiles the second function: "Cannot redeclare function". */
final class CnTwiceFunction
{
    public const A = 1;
}

function cn_twice(): int
{
    return 1;
}

function CN_TWICE(): int
{
    return 2;
}

}

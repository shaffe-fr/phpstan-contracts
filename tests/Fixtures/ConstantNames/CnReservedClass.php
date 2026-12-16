<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames;

/** PHP stops the whole file when it compiles it: "Cannot use 'mixed' as class name as it is reserved". */
final class CnReservedClass
{
    public const A = 1;
}

interface Mixed
{
}

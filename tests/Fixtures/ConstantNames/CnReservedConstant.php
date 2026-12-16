<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP stops the whole file when it compiles it: "Cannot redeclare constant 'null'". */
final class CnReservedConstant
{
    public const A = 1;
}

const null = 1;

}

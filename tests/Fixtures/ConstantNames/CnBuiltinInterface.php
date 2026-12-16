<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP stops the whole file when it declares splobserver, in any case: "Cannot redeclare interface SplObserver". */
final class CnBuiltinInterface
{
    public const A = 1;
}

}

namespace {

interface splobserver
{
}

}

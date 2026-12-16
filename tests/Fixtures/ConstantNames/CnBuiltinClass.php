<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP stops the whole file when it declares Directory: "Cannot redeclare class Directory". */
final class CnBuiltinClass
{
    public const A = 1;
}

}

namespace {

final class Directory
{
}

}

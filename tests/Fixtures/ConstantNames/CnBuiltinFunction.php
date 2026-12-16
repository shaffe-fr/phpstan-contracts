<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP stops the whole file when it compiles str_rot13(): "Cannot redeclare function str_rot13()". */
final class CnBuiltinFunction
{
    public const A = 1;
}

}

namespace {

function str_rot13(string $s): string
{
    return $s;
}

}

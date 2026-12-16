<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** PHP stops the whole file when it declares the second class: "Cannot redeclare class". */
final class CnTwiceClass
{
    public const A = 1;
}

final class CnTwiceOther
{
}

interface cntwiceother
{
}

}

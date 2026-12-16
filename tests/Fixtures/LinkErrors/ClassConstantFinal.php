<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\ClassConstantFinal;

class A
{
    final public const X = 1;
}

class B extends A
{
    public const X = 2;
}

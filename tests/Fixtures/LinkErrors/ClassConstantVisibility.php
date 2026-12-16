<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\ClassConstantVisibility;

class A
{
    public const X = 1;
}

class B extends A
{
    protected const X = 1;
}

<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\ClassConstantNativeType;

class A
{
    public const int X = 1;
}

class B extends A
{
    public const string X = 'a';
}

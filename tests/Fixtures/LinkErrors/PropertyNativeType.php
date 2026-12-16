<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\PropertyNativeType;

class A
{
    public int $p = 1;
}

class B extends A
{
    public string $p = '';
}

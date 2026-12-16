<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\PropertyReadWrite;

class A
{
    public function __construct(public readonly int $p)
    {
    }
}

class B extends A
{
    public int $p;
}

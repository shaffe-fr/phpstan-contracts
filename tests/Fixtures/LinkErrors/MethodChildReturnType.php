<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodChildReturnType;

class A
{
    public function m(): int
    {
        return 1;
    }
}

class B extends A
{
    public function m(): string
    {
        return '';
    }
}

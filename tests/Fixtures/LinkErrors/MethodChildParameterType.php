<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodChildParameterType;

class A
{
    public function m(int $x): void
    {
    }
}

class B extends A
{
    public function m(string $x): void
    {
    }
}

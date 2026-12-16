<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodVisibility;

class A
{
    public function m(): void
    {
    }
}

class B extends A
{
    protected function m(): void
    {
    }
}

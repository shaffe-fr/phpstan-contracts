<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodParentMethodFinal_Trait;

class A
{
    final public function m(): void
    {
    }
}

trait T
{
    public function m(): void
    {
    }
}

final class B extends A
{
    use T;
}

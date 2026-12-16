<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodAbstractOverridingNonAbstract;

class A
{
    public function m(): void
    {
    }
}

abstract class B extends A
{
    abstract public function m(): void;
}

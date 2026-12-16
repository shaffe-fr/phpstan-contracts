<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodVisibility_TraitAgainstParent;

class A
{
    public function m(): void
    {
    }
}

trait T
{
    protected function m(): void
    {
    }
}

final class B extends A
{
    use T;
}

<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodStatic;

class A
{
    public function m(): void
    {
    }
}

class B extends A
{
    public static function m(): void
    {
    }
}

<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodChildParameterType_AbstractTraitOwnMethod;

trait T
{
    abstract public function m(string $x): int;
}

final class C
{
    use T;

    public function m(int $x): int
    {
        return $x;
    }
}

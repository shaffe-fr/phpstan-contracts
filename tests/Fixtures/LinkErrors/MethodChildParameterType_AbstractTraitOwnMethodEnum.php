<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodChildParameterType_AbstractTraitOwnMethodEnum;

trait T
{
    abstract public function m(string $x): int;
}

enum E
{
    use T;

    case A;

    public function m(int $x): int
    {
        return $x;
    }
}

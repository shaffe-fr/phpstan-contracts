<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\EnumMagicMethod;

enum E
{
    case A;

    public function __get(string $name): mixed
    {
        return null;
    }
}

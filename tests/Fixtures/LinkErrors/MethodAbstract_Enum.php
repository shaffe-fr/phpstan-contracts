<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodAbstract_Enum;

interface I
{
    public function m(): void;
}

enum E implements I
{
    case A;
}

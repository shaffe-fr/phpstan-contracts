<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\ClassExtendsInterface;

interface I
{
}

class B extends I
{
}

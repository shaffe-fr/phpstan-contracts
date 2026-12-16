<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\ClassConstantFinal_TraitAgainstInterface;

interface I
{
    final public const X = 1;
}

trait T
{
    public const X = 2;
}

final class C implements I
{
    use T;
}

<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\MethodStatic_AbstractTraitOwnMethod;

trait T
{
    abstract public function m(): int;
}

final class C
{
    use T;

    public static function m(): int
    {
        return 1;
    }
}

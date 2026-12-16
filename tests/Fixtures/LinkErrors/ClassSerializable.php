<?php

declare(strict_types=1);

// Fatal when PHP declares these classes: analysed by PHPStan in AssumedLinkErrorsTest, never loaded.

namespace PhpstanContracts\Tests\Fixtures\LinkErrors\ClassSerializable;

final class C implements \Serializable
{
    public function serialize(): string
    {
        return '';
    }

    public function unserialize(string $data): void
    {
    }
}

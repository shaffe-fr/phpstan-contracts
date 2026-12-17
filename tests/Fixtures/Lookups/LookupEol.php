<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\Lookups;

final class LookupEol
{
    /**
     * @param PHP_EOL $eol
     */
    public function line(string $eol): string
    {
        return $eol;
    }
}

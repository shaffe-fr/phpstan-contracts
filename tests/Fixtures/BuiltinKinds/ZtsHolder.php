<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\BuiltinKinds;

/**
 * PHP_ZTS is an int on PHP 8.3 and a bool from 8.4, so PHP 8.4 and 8.5 stop with a fatal error when they load
 * this file: the fully qualified name is substituted while the file is compiled.
 */
final class ZtsHolder
{
    public const int A = 1;
    public const int B = \PHP_ZTS;
}

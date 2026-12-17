<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants;

/** Two cases with the same value on Linux and macOS, where PHP throws an Error when it evaluates the enum. */
enum Newline: string
{
    case Eol = PHP_EOL;
    case Lf = "\n";
}

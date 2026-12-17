<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\BuiltinKinds;

/** Typed constants that read built-in constants with the same kind on every supported PHP. */
final class FlagsHolder
{
    public const int A = 1;
    public const int FLAGS = JSON_THROW_ON_ERROR;
    /** Its value depends on the PHP version, its kind does not. */
    public const int LEVEL = E_ALL;
    public const int MODE = \PDO::ERRMODE_EXCEPTION;
    public const string FORMAT = \DateTime::ATOM;
}

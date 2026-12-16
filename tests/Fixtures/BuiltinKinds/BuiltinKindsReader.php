<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\BuiltinKinds;

use PhpstanContracts\Attribute\Ensures;

/** Reads constants of classes whose files hold typed constants that read built-in constants. */
final class BuiltinKindsReader
{
    #[Ensures('$result === 1')]
    public static function constantNextToABuildConstant(): int
    {
        return ZtsHolder::A;
    }

    #[Ensures('$result === 1')]
    public static function constantNextToBuiltInConstantsOfOneKind(): int
    {
        return FlagsHolder::A;
    }
}

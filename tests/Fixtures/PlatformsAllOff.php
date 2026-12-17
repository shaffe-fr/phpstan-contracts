<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;

/**
 * Run with every system turned off in contracts.platforms: each method that has a contract is reported once,
 * and a method without one is left alone.
 */
abstract class PlatformsAllOff
{
    #[Ensures('$result === $x')]
    public static function identity(int $x): int
    {
        return $x;
    }

    #[Requires('$x > 0')]
    #[Ensures('$result > 0')]
    public static function positive(int $x): int
    {
        return $x;
    }

    public static function withoutContract(int $x): int
    {
        return $x;
    }

    /**
     * It has no body, which is reported otherwise when a system is on.
     */
    #[Ensures('$result >= 0')]
    abstract public function withoutBody(): int;
}

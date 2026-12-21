<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

final readonly class Trace
{
    public function __construct(public ?int $threshold, public ?TraceOrigin $previous)
    {
    }
}

final readonly class TraceOrigin
{
    public function __construct(public ?int $threshold)
    {
    }
}

/**
 * `$t?->x !== null` holds only when `$t` is not null and `$t->x` is not null.
 */
final class NullsafeNarrowing
{
    #[Ensures('$result >= 0')]
    public static function threshold(?Trace $trace): int
    {
        return $trace?->threshold !== null ? max(0, $trace->threshold) : 0;
    }

    #[Ensures('$result >= 0')]
    public static function twoLevels(?Trace $trace): int
    {
        return $trace?->previous?->threshold !== null ? max(0, $trace->previous->threshold) : 0;
    }

    #[Ensures('$result >= 0')]
    public static function isset(?Trace $trace): int
    {
        return isset($trace?->threshold) ? max(0, $trace->threshold) : 0;
    }

    #[Ensures('$result === ($trace !== null)')]
    public static function theObjectIsNotNull(?Trace $trace): bool
    {
        if ($trace?->threshold !== null) {
            return $trace !== null;
        }

        return $trace !== null;
    }

    #[Ensures('$result === 0')]
    public static function theOtherBranchStaysNullable(?Trace $trace): int
    {
        return $trace?->threshold === null ? $trace->threshold : 0;
    }

    #[Ensures('$result >= 0')]
    public static function narrowedThresholdBroken(?Trace $trace): int
    {
        return $trace?->threshold !== null ? $trace->threshold : 0;
    }
}
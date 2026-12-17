<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * A system PHP runs on, as the proofs tell them apart. The case order is the canonical order of every
 * list of platforms: configuration, messages and the groups of a report.
 *
 * The values are the keys of the `contracts.platforms` setting.
 */
enum Platform: string
{
    case Linux = 'linux';
    case MacOs = 'macos';
    case Windows = 'windows';

    /**
     * The name used in messages.
     */
    public function label(): string
    {
        return match ($this) {
            self::Linux => 'Linux',
            self::MacOs => 'macOS',
            self::Windows => 'Windows',
        };
    }
}

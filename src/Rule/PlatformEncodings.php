<?php

declare(strict_types=1);

namespace PhpstanContracts\Rule;

use PhpstanContracts\Translate\Platform;

/**
 * The proofs of one method, one for each group of platforms, as {@see PlatformProofs} builds them.
 */
final readonly class PlatformEncodings
{
    /**
     * @param list<PlatformGroup> $groups ordered by their first platform, in canonical order; empty when every platform is excluded
     * @param bool $platformDependent whether a platform value was read or a platform was excluded
     * @param list<Platform> $excluded the target platforms on which a #[Requires] of the method is false
     * @param list<array{string, list<Platform>}> $exclusions each excluding #[Requires], in source order: its source and the target platforms it is false on
     * @param string|null $everyPlatformExcluded the message when no target platform is left, then nothing is encoded
     */
    public function __construct(
        public array $groups,
        public bool $platformDependent,
        public array $excluded = [],
        public array $exclusions = [],
        public ?string $everyPlatformExcluded = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Rule;

use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\Platform;

/**
 * Platforms whose proofs are one and the same: their encodings render the same script, so Z3 is asked one
 * question for all of them, or the encoder refused the method on each of them with the same message.
 */
final readonly class PlatformGroup
{
    /**
     * @param list<Platform> $platforms in canonical order, never empty
     * @param string|null $script the rendered script of the encoding, when it was rendered to compare platforms
     */
    public function __construct(
        public array $platforms,
        public ?Encoding $encoding,
        public ?VerificationRejected $rejection,
        public ?string $script = null,
    ) {
    }
}

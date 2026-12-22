<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * What a `loopBound` obligation says about the loop it belongs to: the iterations the proof
 * unrolls, the list the loop visits, and where the bound comes from.
 */
final readonly class LoopBound
{
    public function __construct(
        public int $iterations,
        /** The iterated expression as written, such as `$lines`. */
        public string $subject,
        /** The `#[Requires]` that gave the bound, or null for `contracts.loopUnroll`. */
        public ?string $origin,
        /** Whether a `#[Requires]` can name the list: a parameter, or a property of one. */
        public bool $nameable,
        /** The contract function that is expanded over the keys of the list, such as all(), or null for a foreach. */
        public ?string $function = null,
        /**
         * The variables that an iteration receives from the one before, for a list that nothing bounds, or null.
         *
         * @var list<string>|null
         */
        public ?array $carried = null,
    ) {
    }
}

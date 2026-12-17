<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * One result kept across methods by {@see Lookups::remember()}, with what computing it read and what it is
 * valid for.
 */
final readonly class MemoEntry
{
    /**
     * @param string $version what the entry is valid for, such as the sha1 of a file's contents ('' when none)
     */
    public function __construct(
        public mixed $value,
        public Dependencies $dependencies,
        public string $version,
    ) {
    }
}

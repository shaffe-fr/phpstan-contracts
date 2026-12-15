<?php

declare(strict_types=1);

namespace PhpstanContracts\Smt;

/**
 * One member of a {@see UnionSort}: a value of `$sort`, or, when `$literal` is set, the single
 * value `false` or `true`, which carries no payload.
 */
final readonly class UnionMember
{
    public function __construct(
        public Sort $sort,
        public ?bool $literal = null,
    ) {
    }

    public function hasPayload(): bool
    {
        return $this->literal === null;
    }

    public function key(): string
    {
        return match ($this->literal) {
            false => '#false',
            true => '#true',
            null => $this->sort->smt,
        };
    }

    public function describe(): string
    {
        return match ($this->literal) {
            false => 'false',
            true => 'true',
            null => $this->sort->describe(),
        };
    }

    public function rank(): int
    {
        return match (true) {
            $this->literal === false => 4,
            $this->literal === true => 5,
            $this->sort->isInt() => 0,
            $this->sort->isFloat() => 1,
            $this->sort->isString() => 2,
            $this->sort->isBool() => 3,
            $this->sort->kind === SortKind::Enum => 6,
            default => 7,
        };
    }
}

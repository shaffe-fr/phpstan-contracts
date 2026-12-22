<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Exception\LoopStateChanged;
use PhpstanContracts\Smt\Sort;

/**
 * The proof of a method for lists of any length: a `foreach` over a list without a bound is translated as one
 * arbitrary iteration instead of being unrolled (see {@see StatementTranslator}).
 *
 * The iteration starts from variables of which only the type is known, so that type must be the one that every
 * iteration leaves them with: `$out = []` is an empty array before the loop and a list after `$out[] = $x`. The
 * type is found by encoding the method again each time a body changes one. The loops are numbered in the order they are
 * translated, which is the same in every encoding up to the loop whose types changed.
 */
final class Induction
{
    /** A loop inside unrolled ones has a number per copy, and each can need a new encoding. */
    public const MAX_ENCODINGS = 50;

    /** @var array<int, array<string, Sort>> by loop number and variable, the type found by an earlier encoding */
    private array $sorts = [];

    /** @var array<int, array<string, true>> by loop number and variable, the arrays an iteration can replace by one not built in the method */
    private array $foreign = [];

    private int $loops = 0;

    /** Starts a new encoding of the method. */
    public function restart(): void
    {
        $this->loops = 0;
    }

    public function nextLoop(): int
    {
        return $this->loops++;
    }

    public function loops(): int
    {
        return $this->loops;
    }

    public function sortOf(int $loop, string $variable, Sort $onEntry): Sort
    {
        return $this->sorts[$loop][$variable] ?? $onEntry;
    }

    public function staysBuilt(int $loop, string $variable): bool
    {
        return !isset($this->foreign[$loop][$variable]);
    }

    public function widen(int $loop, string $variable, Sort $sort): never
    {
        $this->sorts[$loop][$variable] = $sort;

        throw new LoopStateChanged();
    }

    public function markForeign(int $loop, string $variable): never
    {
        $this->foreign[$loop][$variable] = true;

        throw new LoopStateChanged();
    }
}

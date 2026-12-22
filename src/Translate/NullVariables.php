<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Exception\VariableTypeFound;
use PhpstanContracts\Smt\Sort;

/**
 * The types of the variables that start as `null`, such as `$best = null;` before a loop.
 *
 * `null` does not say what the variable will hold, and the value that does comes later. So the method is first encoded
 * to look for that value: the variable is `null` and nothing else, and what no path can reach because of that is
 * skipped. The first other value that the variable receives gives its type, and the method is encoded again from the
 * start with a nullable variable. An encoding made while looking is always thrown away, so nothing it skipped is
 * missing from a proof. One object per verified method, shared by its encodings.
 */
final class NullVariables
{
    /** One encoding finds the type of one variable at least. */
    public const MAX_ENCODINGS = 50;

    /** @var array<string, Sort> by place of the assignment of null */
    private array $sorts = [];

    private bool $searching = false;

    /** Starts a new encoding of the method. */
    public function restart(): void
    {
        $this->searching = false;
    }

    public function sortOf(string $place): ?Sort
    {
        return $this->sorts[$place] ?? null;
    }

    /** The encoding in progress holds a variable of which only `null` is known: it only looks for its type. */
    public function search(): void
    {
        $this->searching = true;
    }

    public function isSearching(): bool
    {
        return $this->searching;
    }

    /**
     * @param list<string> $places every place where the variable can have received its null
     */
    public function found(array $places, Sort $sort): never
    {
        foreach ($places as $place) {
            $this->sorts[$place] = $sort;
        }

        throw new VariableTypeFound();
    }
}

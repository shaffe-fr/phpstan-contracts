<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * The files whose top-level code needs a class-like of another file (an edge F → G), for the cycle test of
 * the declaration order: two files that need each other fail to load when one of their classes is loaded
 * first. The answer only depends on the part of the graph reachable from the file, so it is a property
 * of the program, not of the order in which files are asked about.
 */
final class NeedGraph
{
    /**
     * @param callable(string): list<string> $edges the files a file needs, as keys of {@see LoadedFiles::key()}
     */
    public function __construct(private $edges)
    {
    }

    /**
     * Whether the file is on a cycle, and if so the first file it needs, in order, that reaches it back.
     */
    public function cycleThrough(string $file): ?string
    {
        foreach (($this->edges)($file) as $next) {
            if ($next !== $file && $this->reaches($next, $file)) {
                return $next;
            }
        }

        return null;
    }

    /**
     * Whether a path of needs leads from one file to the other.
     */
    public function reaches(string $from, string $target): bool
    {
        $seen = [$from => true];
        $pending = [$from];
        while (($current = array_pop($pending)) !== null) {
            if ($current === $target) {
                return true;
            }
            foreach (($this->edges)($current) as $next) {
                if (!isset($seen[$next])) {
                    $seen[$next] = true;
                    $pending[] = $next;
                }
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Smt;

/**
 * A union such as `int|float`, `float|string` or `int|false`, modelled as a tagged union: an SMT
 * datatype with one constructor per member. The constructor says which member the value is,
 * which is what `is_int()` and `=== false` ask about.
 *
 * The members are in a canonical order, so that two unions with the same members are the same
 * sort whatever order they are written in. A union never holds `null` (a nullable union is the
 * nullable sort of a union), an array or another union.
 */
final readonly class UnionSort
{
    public string $smtName;

    /**
     * @param list<UnionMember> $members in the canonical order of {@see self::compare()}
     */
    public function __construct(public array $members)
    {
        $canonical = implode(',', array_map(static fn (UnionMember $member): string => $member->key(), $members));
        $this->smtName = 'U_' . substr(sha1($canonical), 0, 10);
    }

    /**
     * @param list<UnionMember> $members in any order
     */
    public static function of(array $members): self
    {
        usort($members, self::compare(...));

        return new self($members);
    }

    /**
     * int, float, string, bool, `false`, `true`, then enums and data classes by class name.
     */
    public static function compare(UnionMember $left, UnionMember $right): int
    {
        return [$left->rank(), $left->key()] <=> [$right->rank(), $right->key()];
    }

    public function count(): int
    {
        return count($this->members);
    }

    public function constructorAt(int $position): string
    {
        return $this->smtName . '_' . $position;
    }

    public function accessorAt(int $position): string
    {
        return $this->smtName . '_' . $position . '_v';
    }

    /**
     * The position of the member that has this sort, or of the literal `false` / `true` member
     * when `$literal` is given.
     */
    public function positionOf(Sort $sort, ?bool $literal = null): ?int
    {
        foreach ($this->members as $position => $member) {
            if ($member->literal === $literal && $member->sort->equals($sort)) {
                return $position;
            }
        }

        return null;
    }

    /**
     * The members written as in a PHPDoc type: `int|float`, `float|string`, `int|false`.
     */
    public function describe(): string
    {
        return implode('|', array_map(static fn (UnionMember $member): string => $member->describe(), $this->members));
    }
}

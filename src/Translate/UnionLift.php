<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use LogicException;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\Term;
use PhpstanContracts\Smt\UnionMember;
use PhpstanContracts\Smt\UnionSort;

/**
 * An operation on unions, translated member by member: the operation runs once for each combination
 * of members of its union operands, on their payloads, under the path condition that the operands
 * are those members, and an `ite` over the testers picks the result. That is PHP's promotion:
 * `int|float * 2` is an int multiplication, with its overflow obligation, where the value is an int,
 * and a float multiplication where it is a float.
 *
 * The result has one sort when every combination gives the same sort, and is otherwise a union of
 * the sorts it gives (`int|float + int` is `int|float`).
 */
final class UnionLift
{
    public function __construct(private readonly Encoding $encoding)
    {
    }

    /**
     * @param list<Term> $operands the operands, in the order the operation takes them; those that are not unions are passed as they are
     * @param callable(list<Term>, Term): Term $operation the operation on the payloads, with the path condition of that combination
     */
    public function apply(array $operands, Term $pc, callable $operation): Term
    {
        /** @var list<array{Term, list<Term>}> $cases */
        $cases = [[Smt::bool(true), []]];
        foreach ($operands as $operand) {
            if (!$operand->sort->isUnion() || $operand->sort->union === null) {
                $cases = array_map(static fn (array $case): array => [$case[0], [...$case[1], $operand]], $cases);

                continue;
            }

            $union = $this->encoding->define('u', $operand);
            $next = [];
            foreach ($cases as [$condition, $payloads]) {
                foreach ($union->sort->union->members ?? [] as $position => $member) {
                    if (!$member->hasPayload()) {
                        throw new LogicException('A union with the literal false or true cannot be lifted.');
                    }
                    $next[] = [Smt::all($condition, Smt::unionIs($union, $position)), [...$payloads, Smt::unionPayload($union, $position)]];
                }
            }
            $cases = $next;
        }

        $results = [];
        foreach ($cases as [$condition, $payloads]) {
            $results[] = [$condition, $operation($payloads, Smt::all($pc, $condition))];
        }

        return $this->join($results);
    }

    /**
     * @param list<array{Term, Term}> $results
     */
    private function join(array $results): Term
    {
        if ($results === []) {
            throw new LogicException('A union has members.');
        }


        $sorts = [];
        foreach ($results as [, $result]) {
            $sorts[$result->sort->smt] = $result->sort;
        }

        $target = null;
        if (count($sorts) > 1) {
            $target = Sort::union(UnionSort::of(array_values(array_map(static fn (Sort $sort): UnionMember => new UnionMember($sort), $sorts))));
            $this->encoding->registerSort($target);
        }

        $values = [];
        foreach ($results as [$condition, $result]) {
            if ($target !== null) {
                $position = $target->union?->positionOf($result->sort) ?? throw new LogicException('A result sort is missing from the union.');
                $result = Smt::unionValue($target, $position, $result);
            }
            $values[] = [$condition, $result];
        }

        [, $joined] = array_pop($values);
        foreach (array_reverse($values) as [$condition, $value]) {
            $joined = Smt::ite($condition, $value, $joined);
        }

        return $this->encoding->define('l', $joined);
    }
}

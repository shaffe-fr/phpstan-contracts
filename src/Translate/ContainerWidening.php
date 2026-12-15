<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\Term;

/**
 * A list or a map under a wider element or value type: `array<string, float>` returned as
 * `array<string, float|string>`, `list<int>` passed as `list<int|float>`, `list<int>` as `list<?int>`.
 * PHP does not touch the value; only the type that describes it changes.
 *
 * An SMT array has no `map`, so the wider container is a fresh one that the axioms below pin down, like
 * {@see ListConcat}. The axioms hold for any source, so they are asserted unconditionally.
 */
final class ContainerWidening
{
    /**
     * @param \Closure(Term): Term $inject turns a value of the source element sort into the same value of the wider
     *                                     sort; it must not define constants, since it runs under a quantifier
     */
    public static function widen(Encoding $encoding, Term $source, Sort $target, \Closure $inject): Term
    {
        return $source->sort->isMap()
            ? self::widenMap($encoding, $source, $target, $inject)
            : self::widenList($encoding, $source, $target, $inject);
    }

    /**
     * @param \Closure(Term): Term $inject
     */
    private static function widenList(Encoding $encoding, Term $source, Sort $target, \Closure $inject): Term
    {
        $result = $encoding->fresh('widen', $target);
        $length = Smt::listLength($source);
        $encoding->assert(Smt::eq(Smt::listLength($result), $length));

        $position = Smt::symbol('j!0', Sort::int());
        $cell = Smt::listItem($result, $position);
        $encoding->assert(Smt::forall(
            $position->smt,
            Smt::implies(
                Smt::all(Smt::compare('<=', Smt::int(0), $position), Smt::compare('<', $position, $length)),
                Smt::eq($cell, $inject(Smt::listItem($source, $position))),
            ),
            [$cell],
        ));

        return $result;
    }

    /**
     * @param \Closure(Term): Term $inject
     */
    private static function widenMap(Encoding $encoding, Term $source, Sort $target, \Closure $inject): Term
    {
        $result = $encoding->fresh('widen', $target);
        $encoding->registerMap($source);
        $encoding->assert(Smt::mapSameKeys($result, $source));

        $position = Smt::symbol('j!0', Sort::int());
        $key = Smt::mapKeyAt($source, $position);
        $encoding->assert(Smt::forall(
            $position->smt,
            Smt::implies(
                Smt::all(Smt::compare('<=', Smt::int(0), $position), Smt::compare('<', $position, Smt::mapLength($source))),
                Smt::eq(Smt::mapValue($result, $key), $inject(Smt::mapValue($source, $key))),
            ),
            [$key],
        ));
        $encoding->registerWidenedMap($result, $source, $inject);

        return $result;
    }

    /**
     * A value of the element sort of a widened container as a value of the wider element sort: the constructor
     * of a union member, `some`, or both. It is a term over the value itself, with no definition, because it is
     * also asserted under a quantifier.
     */
    public static function inject(Encoding $encoding, Term $value, Sort $target): Term
    {
        if ($value->sort->equals($target)) {
            return $value;
        }
        if ($target->isNullable() && $target->inner !== null) {
            $encoding->registerSort($target);
            if (!$value->sort->isNullable()) {
                return Smt::some(self::inject($encoding, $value, $target->inner));
            }

            return Smt::ite(
                Smt::isNone($value),
                Smt::none($target),
                Smt::some(self::inject($encoding, Smt::unwrap($value), $target->inner)),
            );
        }

        return self::intoUnion($encoding, $value, $target);
    }

    /**
     * A value of one member of a union, or of a union with fewer members, as a value of the union: the constructor
     * of its member, and for a smaller union the constructor of each member it holds.
     */
    public static function intoUnion(Encoding $encoding, Term $term, Sort $union): Term
    {
        $definition = $union->union ?? throw new \LogicException('intoUnion() needs a union sort.');
        $encoding->registerSort($union);

        if ($term->sort->isUnion() && $term->sort->union !== null) {
            $members = $term->sort->union->members;
            $result = null;
            foreach (array_reverse(array_keys($members)) as $position) {
                $member = $members[$position];
                $target = $definition->positionOf($member->sort, $member->literal) ?? throw new \LogicException('A member of the source union is missing from the target.');
                $value = Smt::unionValue($union, $target, $member->hasPayload() ? Smt::unionPayload($term, $position) : null);
                $result = $result === null ? $value : Smt::ite(Smt::unionIs($term, $position), $value, $result);
            }

            return $result ?? throw new \LogicException('A union has members.');
        }

        if ($term->sort->isBool() && ($term->isTrue() || $term->isFalse())) {
            $literal = $definition->positionOf(Sort::bool(), $term->isTrue());
            if ($literal !== null) {
                return Smt::unionValue($union, $literal);
            }
        }

        $position = $definition->positionOf($term->sort) ?? throw new \LogicException('The value is not a member of the union.');

        return Smt::unionValue($union, $position, $term);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PhpstanContracts\Smt\Term;

/**
 * Builds the condition that a value belongs to the domain its PHPStan type describes.
 *
 * For an input it is an assumption of the proof. For the returned value it is a
 * goal: the method must not return something its own declared type excludes.
 */
final class DomainBuilder
{
    /**
     * No PHP array holds more elements: HT_MAX_SIZE is 2^30 on 64-bit builds.
     */
    public const MAX_LIST_LENGTH = 1073741824;

    /**
     * @param int $depth how many lists enclose the value, which names the bound variable of the next quantifier
     */
    public function constraint(VarSpec $spec, Term $term, bool $isInput, int $depth = 0): Term
    {
        if (!$isInput && $spec->goalRefusal !== null) {
            throw new VerificationRejected($spec->goalRefusal, 0);
        }

        if ($spec->alternatives !== []) {
            return Smt::any(...array_map(
                fn (VarSpec $alternative): Term => $this->constraint($alternative, $term, $isInput, $depth),
                $spec->alternatives,
            ));
        }

        if ($spec->constant !== null) {
            return $this->constantConstraint($spec, $term);
        }

        return match ($spec->sort->kind) {
            SortKind::Int => $isInput || $spec->min !== null || $spec->max !== null
                ? Smt::inRange($term, $spec->min ?? PHP_INT_MIN, $spec->max ?? PHP_INT_MAX)
                : Smt::bool(true),
            SortKind::String => Smt::all(
                $spec->nonEmpty ? Smt::compare('>', Smt::length($term), Smt::int(0)) : Smt::bool(true),
                ...array_map(static fn (StringFact $fact): Term => $fact->holds($term), $spec->facts),
            ),
            SortKind::Nullable => $spec->inner === null
                ? Smt::bool(true)
                : Smt::implies(
                    Smt::not(Smt::isNone($term)),
                    $this->constraint($spec->inner, Smt::unwrap($term), $isInput, $depth),
                ),
            SortKind::Record => Smt::all(...array_map(
                fn (string $name, VarSpec $field): Term => $this->constraint($field, Smt::field($term, $name), $isInput, $depth),
                array_keys($spec->fields),
                array_values($spec->fields),
            )),
            SortKind::Shape => Smt::all(...array_map(
                fn (string $key, VarSpec $field): Term => $this->constraint($field, Smt::shapeField($term, $key), $isInput, $depth),
                array_map(strval(...), array_keys($spec->fields)),
                array_values($spec->fields),
            )),
            SortKind::List => $this->listConstraint($spec, $term, $isInput, $depth),
            SortKind::Map => $this->mapConstraint($spec, $term, $isInput, $depth),
            SortKind::Union => Smt::all(...array_map(
                fn (int $position, VarSpec $member): Term => $spec->sort->union?->members[$position]->hasPayload() === true
                    ? Smt::implies(Smt::unionIs($term, $position), $this->constraint($member, Smt::unionPayload($term, $position), $isInput, $depth))
                    : Smt::bool(true),
                array_keys($spec->members),
                $spec->members,
            )),
            default => Smt::bool(true),
        };
    }

    /**
     * What is true of every PHP value of a type, with no more known about it: its ints are in the int range, and its
     * arrays have a length, elements and an order that PHP arrays can have. Null when the type says all of it.
     */
    public static function anyValueOf(Sort $sort): ?VarSpec
    {
        switch ($sort->kind) {
            case SortKind::Int:
                return new VarSpec($sort);
            case SortKind::Nullable:
                $inner = $sort->inner === null ? null : self::anyValueOf($sort->inner);

                return $inner === null ? null : new VarSpec($sort, inner: $inner);
            case SortKind::Record:
            case SortKind::Shape:
                $fields = array_filter(array_map(self::anyValueOf(...), $sort->record->fields ?? $sort->shape->fields ?? []));

                return $fields === [] ? null : new VarSpec($sort, fields: $fields);
            case SortKind::List:
                return new VarSpec($sort, element: $sort->element === null ? null : self::anyValueOf($sort->element));
            case SortKind::Map:
                return new VarSpec(
                    $sort,
                    element: $sort->element === null ? null : self::anyValueOf($sort->element),
                    key: $sort->key === null ? null : self::anyValueOf($sort->key),
                );
            default:
                // A union is left without its ranges: less is known, which is always allowed.
                return null;
        }
    }

    /**
     * The domain of a key of a map. Every string of a script is a byte string (see {@see \PhpstanContracts\Solver\ScriptRenderer}),
     * so a string key needs no constraint of its own beyond its type.
     */
    public function keyConstraint(VarSpec $spec, Term $key, bool $isInput): Term
    {
        if (!$isInput && $spec->goalRefusal !== null) {
            throw new VerificationRejected($spec->goalRefusal, 0);
        }
        if ($spec->alternatives !== []) {
            return Smt::any(...array_map(fn (VarSpec $alternative): Term => $this->keyConstraint($alternative, $key, $isInput), $spec->alternatives));
        }
        if ($spec->constant !== null) {
            return $this->constantConstraint($spec, $key);
        }
        if ($spec->sort->isString()) {
            return Smt::all(
                $spec->nonEmpty ? Smt::compare('>', Smt::length($key), Smt::int(0)) : Smt::bool(true),
                ...array_map(static fn (StringFact $fact): Term => $fact->holds($key), $spec->facts),
            );
        }

        return $this->constraint($spec, $key, $isInput);
    }

    private function constantConstraint(VarSpec $spec, Term $term): Term
    {
        $case = $spec->constant;
        if ($case === null) {
            return Smt::bool(true);
        }

        return match (true) {
            is_bool($case) => Smt::eq($term, Smt::bool($case)),
            $spec->sort->isString() => Smt::eq($term, Smt::stringLiteral($case)),
            default => Smt::eq($term, Smt::symbol(($spec->sort->enum ?? throw new \LogicException('An enum case needs an enum sort.'))->constructorOf($case), $spec->sort)),
        };
    }

    /**
     * A list has between 0 and 2^30 elements, at least one for a `non-empty-list`, and each
     * element is in the domain of its type: `forall k in [0, count): D(l[k])`, triggered by
     * the read of an element. The length bound is only assumed for an input; a built list
     * has the length its construction gives it.
     */
    private function listConstraint(VarSpec $spec, Term $term, bool $isInput, int $depth): Term
    {
        $length = Smt::listLength($term);
        $bounds = $isInput
            ? Smt::all(
                Smt::compare('>=', $length, Smt::int(0)),
                Smt::compare('<=', $length, Smt::int(self::MAX_LIST_LENGTH)),
            )
            : Smt::bool(true);
        $nonEmpty = Smt::all(
            $spec->nonEmpty ? Smt::compare('>=', $length, Smt::int(1)) : Smt::bool(true),
            // A list shape has its length as an input and as a goal: returning [$a] for array{string, string} breaks it.
            $spec->length === null ? Smt::bool(true) : Smt::eq($length, Smt::int($spec->length)),
        );

        $elements = Smt::bool(true);
        if ($spec->element !== null) {
            $variable = Smt::symbol('k!' . $depth, Sort::int());
            $item = Smt::listItem($term, $variable);
            $domain = $this->constraint($spec->element, $item, $isInput, $depth + 1);
            $elements = Smt::forall(
                $variable->smt,
                Smt::implies(Smt::hasKey($term, $variable), $domain),
                [$item],
            );
        }

        return Smt::all($bounds, $nonEmpty, $elements);
    }

    /**
     * An ordered map has between 0 and 2^30 entries (at least one for a `non-empty-array`), and every
     * position below the count holds a key of its key type and a value of its value type:
     * `forall k in [0, count): D(keys[k]) and D(vals[keys[k]])`, triggered by the read of a key. For an
     * input, the position of that key is also `k`, which makes the keys distinct. The other half of the
     * link between keys and positions is asserted for each key term of the method, see {@see MapKeys}.
     */
    private function mapConstraint(VarSpec $spec, Term $term, bool $isInput, int $depth): Term
    {
        $length = Smt::mapLength($term);
        $bounds = $isInput
            ? Smt::all(
                Smt::compare('>=', $length, Smt::int(0)),
                Smt::compare('<=', $length, Smt::int(self::MAX_LIST_LENGTH)),
            )
            : Smt::bool(true);
        $nonEmpty = $spec->nonEmpty ? Smt::compare('>=', $length, Smt::int(1)) : Smt::bool(true);

        $position = Smt::symbol('k!' . $depth, Sort::int());
        $key = Smt::mapKeyAt($term, $position);
        $parts = [
            $isInput ? Smt::eq(Smt::mapPosition($term, $key), $position) : Smt::bool(true),
            $spec->key === null ? Smt::bool(true) : $this->keyConstraint($spec->key, $key, $isInput),
            $spec->element === null ? Smt::bool(true) : $this->constraint($spec->element, Smt::mapValue($term, $key), $isInput, $depth + 1),
        ];
        $entries = Smt::forall($position->smt, Smt::implies(Smt::hasKey($term, $position), Smt::all(...$parts)), [$key]);

        return Smt::all($bounds, $nonEmpty, $entries);
    }
}

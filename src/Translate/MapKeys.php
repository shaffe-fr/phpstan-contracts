<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Term;

/**
 * The ground key instances of the ordered map encoding.
 *
 * A map holds its keys in insertion order (`keys[0..len)`) and, for each key, its position (`pos[k]`,
 * negative when the key is absent). The positional axiom of {@see DomainBuilder} says that the key at a
 * position has that position; the other half of the link, "a present key sits at a position below the
 * count that holds it", would be `forall k: String`, which Z3 does not decide (measured: every
 * satisfiable check answers `unknown`). It is asserted instead for each pair of a map term and a key term
 * that the method mentions:
 *
 * `pos[k] >= 0  =>  pos[k] < len and keys[pos[k]] = k`
 *
 * and, for a map that comes from the caller, the domain of its keys and of its values at that key.
 *
 * Every instance is true of every real PHP array, so asserting it cannot exclude a real execution. A
 * model that satisfies the positional axiom and the instances can be repaired at the keys the formula
 * never mentions (set `pos` to -1 unless the key is one of `keys[0..len)`) without changing anything the
 * formula observes, so it is a genuine set of PHP arrays: no counterexample is spurious.
 *
 * Each new map is paired with every key of its key sort already registered, and each new key with every
 * map, each pair once. The caller asserts the terms returned. A map that the method builds from maps that
 * have their instances is not registered at all: its definition carries them (see {@see Encoding::define()}).
 */
final class MapKeys
{
    /** @var array<string, array{map: Term, input: VarSpec|null, guard: Term}> by the SMT text of the map */
    private array $maps = [];

    /** @var array<string, Term> by the sort and the SMT text of the key */
    private array $keys = [];

    /** @var array<string, true> the pairs whose link is asserted, as `map|key` */
    private array $linked = [];

    /** @var array<string, true> the pairs whose input domain is asserted, as `map|key` */
    private array $constrained = [];

    /** @var list<array{target: Term, source: Term, inject: \Closure(Term): Term}> the maps defined as the widened copy of another */
    private array $links = [];

    public function __construct(private readonly DomainBuilder $domains)
    {
    }

    /**
     * Whether the instances of a map term are asserted, at every key of the method.
     */
    public function hasMap(string $smt): bool
    {
        return isset($this->maps[$smt]);
    }

    /**
     * @return list<Term> what to assert now
     */
    public function addMap(Term $map, ?VarSpec $input = null, ?Term $guard = null): array
    {
        if (!$map->sort->isMap()) {
            throw new \LogicException('Expected a map term, got a ' . $map->sort->describe() . '.');
        }

        $known = $this->maps[$map->smt] ?? null;
        $this->maps[$map->smt] = [
            'map' => $map,
            'input' => $input ?? $known['input'] ?? null,
            'guard' => $guard ?? $known['guard'] ?? Smt::bool(true),
        ];

        $instances = [];
        foreach ($this->keys as $key) {
            if ($key->sort->equals($map->sort->key ?? $key->sort)) {
                array_push($instances, ...$this->instances($this->maps[$map->smt], $key));
            }
        }

        return $instances;
    }

    /**
     * A map that is the copy of another with each value turned into a wider type by `$inject` (see
     * {@see ContainerWidening}): at every key of the method, the value of the copy is the injected value of the
     * source. The quantified axiom of the copy says the same at every position; this is the ground form that
     * Z3 does not have to find by instantiation.
     *
     * @param \Closure(Term): Term $inject
     * @return list<Term> what to assert now
     */
    public function addLink(Term $target, Term $source, \Closure $inject): array
    {
        $this->links[] = ['target' => $target, 'source' => $source, 'inject' => $inject];
        $instances = [];
        foreach ($this->keys as $key) {
            if ($key->sort->equals($source->sort->key ?? $key->sort)) {
                $instances[] = $this->widenedValue($target, $source, $inject, $key);
            }
        }
        return $instances;
    }

    /**
     * @return list<Term> what to assert now
     */
    public function addKey(Term $key): array
    {
        if (!$key->sort->isInt() && !$key->sort->isString()) {
            throw new \LogicException('A map key is an int or a string, not a ' . $key->sort->describe() . '.');
        }

        $name = $key->sort->smt . '|' . $key->smt;
        if (isset($this->keys[$name])) {
            return [];
        }
        $this->keys[$name] = $key;

        $instances = [];
        foreach ($this->maps as $entry) {
            if ($entry['map']->sort->key?->equals($key->sort) === true) {
                array_push($instances, ...$this->instances($entry, $key));
            }
        }
        foreach ($this->links as $link) {
            if ($link['source']->sort->key?->equals($key->sort) === true) {
                $instances[] = $this->widenedValue($link['target'], $link['source'], $link['inject'], $key);
            }
        }

        return $instances;
    }

    /**
     * @param \Closure(Term): Term $inject
     */
    private function widenedValue(Term $target, Term $source, \Closure $inject, Term $key): Term
    {
        return Smt::implies(Smt::mapHasKey($source, $key), Smt::eq(Smt::mapValue($target, $key), $inject(Smt::mapValue($source, $key))));
    }

    /**
     * @param array{map: Term, input: VarSpec|null, guard: Term} $entry
     * @return list<Term>
     */
    private function instances(array $entry, Term $key): array
    {
        $map = $entry['map'];
        $pair = $map->smt . '|' . $key->sort->smt . '|' . $key->smt;
        $instances = [];

        $position = Smt::mapPosition($map, $key);
        $present = Smt::mapHasKey($map, $key);
        if (!isset($this->linked[$pair])) {
            $this->linked[$pair] = true;
            $instances[] = Smt::implies($present, Smt::all(
                Smt::compare('<', $position, Smt::mapLength($map)),
                Smt::eq(Smt::mapKeyAt($map, $position), $key),
            ));
        }

        $input = $entry['input'];
        if ($input !== null && !isset($this->constrained[$pair])) {
            $this->constrained[$pair] = true;
            $domain = Smt::all(
                $input->key === null ? Smt::bool(true) : $this->domains->keyConstraint($input->key, $key, true),
                $input->element === null ? Smt::bool(true) : $this->domains->constraint($input->element, Smt::mapValue($map, $key), true),
            );
            $instances[] = Smt::implies(Smt::all($entry['guard'], $present), $domain);
        }

        return $instances;
    }
}

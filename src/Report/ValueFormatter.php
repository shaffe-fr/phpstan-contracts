<?php

declare(strict_types=1);

namespace PhpstanContracts\Report;

use PhpstanContracts\Smt\RecordSort;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PhpstanContracts\Translate\ProbePlanner;

/**
 * Turns a value read back from Z3 (an S-expression) into the PHP the user would write.
 */
final class ValueFormatter
{
    /** What the long form of a list holds between its length and its first elements, which is not a PHP literal. */
    public const LONG_LIST = ' elements starting with [';

    /** What the long form of a map holds between its count and its first entries, which is not a PHP literal either. */
    public const LONG_MAP = ' entries starting with [';

    /** A record with more fields than this prints only the fields the method reads, see {@see self::eliding()}. */
    public const ELIDE_ABOVE = 4;

    /** @var array<string, true>|null the record fields that the proof reads, as "record sort|field", or null to print every field */
    private ?array $reads = null;

    /**
     * A formatter for the inputs of a counterexample: a record of more than {@see self::ELIDE_ABOVE} fields prints only
     * the fields that the method and its contracts read, and `...` for the others, which any value of their type fills.
     *
     * @param array<string, true> $reads
     */
    public function eliding(array $reads): self
    {
        $formatter = clone $this;
        $formatter->reads = $reads;

        return $formatter;
    }
    /**
     * @param string|list<mixed>|null $raw
     * @param string $term the SMT term whose value `$raw` is, which names the probes of the lists inside it
     * @param array<string, string|list<mixed>> $probes the answers of Z3 by term, see {@see ProbePlanner}
     */
    public function format(Sort $sort, string|array|null $raw, string $term = '', array $probes = []): string
    {
        if ($raw === null) {
            return 'any';
        }
        if (is_array($raw)) {
            $raw = $this->resolveLets($raw);
        }

        return match ($sort->kind) {
            SortKind::Int => $this->integer($raw),
            SortKind::Bool => $raw === 'true' ? 'true' : 'false',
            SortKind::Float => $this->float($raw),
            SortKind::String => $this->string(is_string($raw) ? $raw : ''),
            SortKind::Enum => $sort->enum?->displayConstructor(is_string($raw) ? $raw : '') ?? 'enum',
            SortKind::Nullable => $this->nullable($sort, $raw, $term, $probes),
            SortKind::Record => $this->record($sort, $raw, $term, $probes),
            SortKind::Shape => $this->shape($sort, $raw, $term, $probes),
            SortKind::List => $this->list($sort, $raw, $term, $probes),
            SortKind::Map => $this->map($sort, $raw, $term, $probes),
            SortKind::Union => $this->union($sort, $raw, $term, $probes),
            SortKind::EmptyList => '[]',
            SortKind::Null => 'null',
            SortKind::Never => 'never',
        };
    }

    /**
     * Z3 shares a repeated array in a model with `(let ((a!1 <array>)) (mk_List_Int 1 a!1))`; the
     * bound names are replaced by their values so that a datatype value is always the constructor
     * applied to its fields.
     *
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $bound
     * @return string|list<mixed>
     */
    private function resolveLets(string|array $raw, array $bound = []): string|array
    {
        if (is_string($raw)) {
            return $bound[$raw] ?? $raw;
        }
        if (($raw[0] ?? null) === 'let' && count($raw) === 3 && is_array($raw[1])) {
            $inner = $bound;
            foreach ($raw[1] as $binding) {
                if (is_array($binding) && count($binding) === 2 && is_string($binding[0]) && (is_string($binding[1]) || is_array($binding[1]))) {
                    /** @var string|list<mixed> $value */
                    $value = $binding[1];
                    $inner[$binding[0]] = $this->resolveLets($value, $bound);
                }
            }

            /** @var string|list<mixed> $body */
            $body = $raw[2];

            return $this->resolveLets($body, $inner);
        }

        $parts = [];
        foreach ($raw as $part) {
            /** @var string|list<mixed> $part */
            $parts[] = $this->resolveLets($part, $bound);
        }

        return $parts;
    }

    /**
     * @param string|array<mixed> $raw
     */
    private function integer(string|array $raw): string
    {
        if (is_array($raw) && count($raw) === 2 && $raw[0] === '-' && is_string($raw[1])) {
            return '-' . $raw[1];
        }

        return is_string($raw) ? $raw : '?';
    }

    /**
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $probes
     */
    private function nullable(Sort $sort, string|array $raw, string $term, array $probes): string
    {
        if (!is_array($raw) || $sort->inner === null) {
            return 'null';
        }

        /** @var string|list<mixed>|null $payload */
        $payload = $raw[1] ?? null;

        return $this->format($sort->inner, $payload, $term === '' ? '' : ProbePlanner::payload($term, $sort), $probes);
    }

    /**
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $probes
     */
    private function record(Sort $sort, string|array $raw, string $term, array $probes): string
    {
        if ($sort->record?->opaque !== null) {
            $short = $sort->record->shortName();
            if (isset($this->reads[$sort->smt . '|' . RecordSort::INSTANT]) && is_array($raw)) {
                // Only the order of the dates counts: counted in seconds, their instants are dates in that order.
                /** @var string|list<mixed> $instant */
                $instant = $raw[1] ?? '?';

                return sprintf('%s(%s)', $short, self::date($this->integer($instant)));
            }

            // Any non-null value reproduces it: the proof reads nothing but whether the value is null.

            return (preg_match('/^[AEIOU]/i', $short) === 1 ? 'an ' : 'a ') . $short;
        }
        if (!is_array($raw) || $sort->record === null) {
            return $sort->describe();
        }

        $parts = [];
        $position = 1;
        $elide = $this->reads !== null && count($sort->record->fields) > self::ELIDE_ABOVE;
        $elided = false;
        foreach ($sort->record->fields as $name => $fieldSort) {
            /** @var string|list<mixed>|null $value */
            $value = $raw[$position++] ?? null;
            if ($elide && !isset($this->reads[$sort->smt . '|' . $name])) {
                $elided = true;
                continue;
            }
            $fieldTerm = $term === '' ? '' : sprintf('(%s %s)', $sort->record->accessor((string) $name), $term);
            $formatted = $this->format($fieldSort, $value, $fieldTerm, $probes);
            $parts[] = $sort->record->objectShape ? sprintf('%s => %s', var_export((string) $name, true), $formatted) : sprintf('%s: %s', $name, $formatted);
        }

        if ($elided) {
            $parts[] = '...';
        }
        if ($sort->record->objectShape) {
            // A stdClass with these properties, written as PHP builds one.
            return sprintf('(object) [%s]', implode(', ', $parts));
        }

        return sprintf('%s(%s)', $sort->record->shortName(), implode(', ', $parts));
    }

    private static function date(string $seconds): string
    {
        return is_numeric($seconds) && (int) $seconds >= RecordSort::FIRST_INSTANT && (int) $seconds <= RecordSort::LAST_INSTANT
            ? gmdate('Y-m-d H:i:s', (int) $seconds) . ' UTC'
            : '@' . $seconds;
    }

    /**
     * The value of the member the union holds: `5`, `2.5`, `'abc'`, `false`. The model gives
     * the constructor of the member, applied to its payload when it has one.
     *
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $probes
     */
    private function union(Sort $sort, string|array $raw, string $term, array $probes): string
    {
        $definition = $sort->union;
        if ($definition === null) {
            return $sort->describe();
        }

        $constructor = is_array($raw) ? ($raw[0] ?? null) : $raw;
        foreach ($definition->members as $position => $member) {
            if ($constructor !== $definition->constructorAt($position)) {
                continue;
            }
            if (!$member->hasPayload()) {
                return $member->literal === true ? 'true' : 'false';
            }

            /** @var string|list<mixed>|null $payload */
            $payload = is_array($raw) ? ($raw[1] ?? null) : null;
            $payloadTerm = $term === '' ? '' : sprintf('(%s %s)', $definition->accessorAt($position), $term);

            return $this->format($member->sort, $payload, $payloadTerm, $probes);
        }

        return $sort->describe();
    }

    /**
     * `['total' => 1, 'label' => 'x']`, the keys in the order of the declared type.
     *
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $probes
     */
    private function shape(Sort $sort, string|array $raw, string $term, array $probes): string
    {
        $definition = $sort->shape;
        if (!is_array($raw) || $definition === null) {
            return $sort->describe();
        }

        $values = [];
        foreach (array_values($definition->fields) as $position => $fieldSort) {
            $key = $definition->keys()[$position];
            /** @var string|list<mixed>|null $value */
            $value = $raw[$position + 1] ?? null;
            $fieldTerm = $term === '' ? '' : sprintf('(%s %s)', $definition->accessorAt($position), $term);
            $values[$key] = $this->format($fieldSort, $value, $fieldTerm, $probes);
        }

        $parts = [];
        foreach ($sort->displayOrder ?? $definition->keys() as $key) {
            if (isset($values[$key])) {
                $parts[] = sprintf('%s => %s', $this->quote($key), $values[$key]);
            }
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * `[51, 3]`, or `a list of 28224 elements starting with [3, ...]` when the list is
     * longer than what is probed: that form is not a PHP literal, so it shows the first element only. It is kept
     * mostly for a loop bound, where only the length matters, and ten copies of an element would only hide it.
     *
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $probes
     */
    private function list(Sort $sort, string|array $raw, string $term, array $probes): string
    {
        $element = $sort->element;
        if (!is_array($raw) || $element === null) {
            return $sort->describe();
        }

        $length = $this->integer(is_array($raw[1] ?? null) || is_string($raw[1] ?? null) ? $raw[1] : '?');
        if ($term === '' || preg_match('/^-?\d+$/', $length) !== 1) {
            return $length === '0' ? '[]' : $sort->describe();
        }

        $shown = [];
        $count = min((int) $length, ProbePlanner::MAX_ELEMENTS);
        for ($index = 0; $index < $count; ++$index) {
            $itemTerm = ProbePlanner::item($term, $sort, $index);
            $shown[] = $this->format($element, $probes[$itemTerm] ?? null, $itemTerm, $probes);
        }

        if ((int) $length > ProbePlanner::MAX_ELEMENTS) {
            return sprintf('a list of %s%s%s, ...]', $length, self::LONG_LIST, $shown[0]);
        }

        return '[' . implode(', ', $shown) . ']';
    }

    /**
     * `['kg' => 1.0, 'g' => 0.001]`, the entries in insertion order, which is part of the value: `===` compares
     * it. A string key that PHP turns into an int (`'1'`) is printed as that int, as `var_export` shows it. A map
     * with more entries than are probed prints `an array of 28224 entries starting with ['a' => 1, ...]`, which is
     * not a PHP literal, with its first entry only, as for a list.
     *
     * @param string|list<mixed> $raw
     * @param array<string, string|list<mixed>> $probes
     */
    private function map(Sort $sort, string|array $raw, string $term, array $probes): string
    {
        $value = $sort->element;
        $keySort = $sort->key;
        if (!is_array($raw) || $value === null || $keySort === null) {
            return $sort->describe();
        }

        $count = $this->integer(is_array($raw[1] ?? null) || is_string($raw[1] ?? null) ? $raw[1] : '?');
        if ($term === '' || preg_match('/^-?\d+$/', $count) !== 1) {
            return $count === '0' ? '[]' : $sort->describe();
        }

        $shown = [];
        $entries = min((int) $count, ProbePlanner::MAX_ELEMENTS);
        for ($index = 0; $index < $entries; ++$index) {
            $keyTerm = ProbePlanner::mapKey($term, $sort, $index);
            $valueTerm = ProbePlanner::mapValue($term, $sort, $keyTerm);
            $shown[] = $this->key($keySort, $probes[$keyTerm] ?? null) . ' => ' . $this->format($value, $probes[$valueTerm] ?? null, $valueTerm, $probes);
        }

        if ((int) $count > ProbePlanner::MAX_ELEMENTS) {
            return sprintf('an array of %s%s%s, ...]', $count, self::LONG_MAP, $shown[0]);
        }

        return '[' . implode(', ', $shown) . ']';
    }

    /**
     * @param string|list<mixed>|null $raw
     */
    private function key(Sort $sort, string|array|null $raw): string
    {
        if ($raw === null) {
            return 'any';
        }
        if (is_array($raw)) {
            $raw = $this->resolveLets($raw);
        }
        if (!$sort->isString()) {
            return $this->integer($raw);
        }

        $bytes = $this->bytes(is_string($raw) ? $raw : '');

        return (string) (int) $bytes === $bytes ? $bytes : $this->quote($bytes);
    }

    /**
     * @param string|list<mixed> $raw
     */
    private function float(string|array $raw): string
    {
        if (!is_array($raw)) {
            return '?';
        }

        if (($raw[0] ?? null) === '_') {
            return match ($raw[1] ?? null) {
                'NaN' => 'NAN',
                '+oo' => 'INF',
                '-oo' => '-INF',
                '+zero' => '0.0',
                '-zero' => '-0.0',
                default => '?',
            };
        }

        if (($raw[0] ?? null) === 'fp' && count($raw) === 4) {
            $sign = $this->bits($raw[1]);
            $exponent = $this->bits($raw[2]);
            $mantissa = $this->bits($raw[3]);
            $pattern = ($sign << 63) | ($exponent << 52) | $mantissa;
            $unpacked = unpack('E', pack('J', $pattern));

            return is_array($unpacked) ? var_export($unpacked[1], true) : '?';
        }

        return '?';
    }

    private function bits(mixed $literal): int
    {
        if (!is_string($literal)) {
            return 0;
        }

        return match (true) {
            str_starts_with($literal, '#b') => (int) bindec(substr($literal, 2)),
            str_starts_with($literal, '#x') => (int) hexdec(substr($literal, 2)),
            default => 0,
        };
    }

    /**
     * Z3 prints a string literal with `""` for a quote and `\u{h}` for non-printable bytes.
     */
    private function string(string $literal): string
    {
        return $this->quote($this->bytes($literal));
    }

    /**
     * The bytes of a string literal of Z3.
     */
    private function bytes(string $literal): string
    {
        $body = substr($literal, 1, -1);
        $body = str_replace('""', '"', $body);
        $bytes = preg_replace_callback(
            '/\\\\u\{([0-9a-fA-F]+)\}/',
            static fn (array $m): string => hexdec($m[1]) <= 255 ? chr((int) hexdec($m[1])) : '?',
            $body,
        ) ?? $body;

        return $bytes;
    }

    /**
     * The PHP literal for a byte string.
     */
    private function quote(string $bytes): string
    {
        // \z, not $: $ also matches before a final line break, which would be printed raw.
        if (preg_match('/^[\x20-\x7E]*\z/', $bytes) === 1) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $bytes) . "'";
        }

        $escaped = '';
        foreach (str_split($bytes) as $character) {
            $code = ord($character);
            $escaped .= match (true) {
                $character === '"' || $character === '\\' || $character === '$' => '\\' . $character,
                $code >= 0x20 && $code <= 0x7E => $character,
                default => sprintf('\\x%02X', $code),
            };
        }

        return '"' . $escaped . '"';
    }
}

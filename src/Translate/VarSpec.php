<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\Sort;

/**
 * What PHPStan knows about a value's type, in the shape the encoder needs:
 * the SMT sort plus the domain restrictions the sort alone cannot express.
 */
final readonly class VarSpec
{
    /**
     * @param array<string, VarSpec> $fields record fields by name, or the fields of an array shape by key in canonical order
     * @param VarSpec|null $element the element of a list, or the value of a map
     * @param VarSpec|null $key the key of a map
     * @param list<VarSpec> $alternatives the members of a union of one sort, such as 'kg'|'g' or int<0, 10>|int<20, 30>: the value is in one of them
     * @param list<VarSpec> $members the members of a union of several sorts, in the order of its {@see \PhpstanContracts\Smt\UnionSort}
     * @param list<StringFact> $facts what the accessory types of a string state about its bytes
     * @param string|bool|null $constant the only value of a string, bool or enum type: a string constant, a bool constant or the name of an enum case
     * @param string|null $goalRefusal why the type cannot be a goal (a return type or a property): it holds, as an input, a weaker assumption
     * @param int|null $length the only length of a list, for a list shape such as array{string, string}
     */
    public function __construct(
        public Sort $sort,
        public ?int $min = null,
        public ?int $max = null,
        public ?VarSpec $inner = null,
        public array $fields = [],
        public bool $nonEmpty = false,
        public string $description = '',
        public ?VarSpec $element = null,
        public array $alternatives = [],
        public array $members = [],
        public array $facts = [],
        public string|bool|null $constant = null,
        public ?string $goalRefusal = null,
        public ?VarSpec $key = null,
        public ?int $length = null,
    ) {
    }
}

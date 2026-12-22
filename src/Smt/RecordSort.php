<?php

declare(strict_types=1);

namespace PhpstanContracts\Smt;

/**
 * A readonly data class modelled as an SMT datatype with a single constructor
 * whose arguments are the fields, in declaration order.
 */
final readonly class RecordSort
{
    /** The field that orders the dates. No code can read it: it is not a property of the class. */
    public const INSTANT = 'instant';

    /** The seconds from 1970 to the first second of the year 1, and to the last one of the year 9999. */
    public const FIRST_INSTANT = -62_135_596_800;
    public const LAST_INSTANT = 253_402_300_799;

    /**
     * @param array<string, Sort> $fields field name => sort
     * @param list<string>|null $constructorOrder constructor parameter names, or null when `new` is not supported
     * @param array<string, string> $unmodelled properties left out of the model => why reading them is rejected
     * @param string|null $opaque for a date, why nothing but whether it is null and its order can be read; its only field is {@see self::INSTANT}
     * @param bool $objectShape whether the record is an object{...} of PHPDoc, a plain object whose class is not known
     */
    public function __construct(
        public string $className,
        public string $smtName,
        public array $fields,
        public ?array $constructorOrder,
        public ?string $constructionRefusal,
        public array $unmodelled = [],
        public ?string $opaque = null,
        public bool $objectShape = false,
    ) {
    }

    public function constructorName(): string
    {
        return 'mk_' . $this->smtName;
    }

    public function accessor(string $field): string
    {
        return $this->smtName . SmtName::SEPARATOR . SmtName::of($field);
    }

    public function shortName(): string
    {
        if ($this->objectShape) {
            return 'object';
        }
        $position = strrpos($this->className, '\\');

        return $position === false ? $this->className : substr($this->className, $position + 1);
    }
}

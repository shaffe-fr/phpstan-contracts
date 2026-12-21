<?php

declare(strict_types=1);

namespace PhpstanContracts\Smt;

/**
 * A readonly data class modelled as an SMT datatype with a single constructor
 * whose arguments are the fields, in declaration order.
 */
final readonly class RecordSort
{
    /**
     * @param array<string, Sort> $fields field name => sort
     * @param list<string>|null $constructorOrder constructor parameter names, or null when `new` is not supported
     * @param array<string, string> $unmodelled properties left out of the model => why reading them is rejected
     * @param string|null $opaque why nothing but whether the value is null can be read, for a value whose state is not modelled at all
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

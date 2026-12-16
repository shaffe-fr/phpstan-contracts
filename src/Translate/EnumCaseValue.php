<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * An enum case as a value of {@see ConstantEvaluator}. It is inert: no host operator ever receives it.
 */
final class EnumCaseValue
{
    public function __construct(
        public readonly string $enum,
        public readonly string $case,
    ) {
    }

    public function is(self $other): bool
    {
        return strcasecmp($this->enum, $other->enum) === 0 && $this->case === $other->case;
    }

    public function describe(): string
    {
        return $this->enum . '::' . $this->case;
    }
}

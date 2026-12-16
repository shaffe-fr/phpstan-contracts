<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * Where an initializer is evaluated: the class `self` names (the using class for a member of a trait),
 * its parent, and the namespace of the declaration.
 */
final class EvaluationScope
{
    /**
     * @param bool $traitOwn the members of a trait evaluated in the trait's own file, where PHP cannot resolve self, parent or static
     */
    public function __construct(
        public readonly ?string $class,
        public readonly ?string $parent,
        public readonly ?string $namespace,
        public readonly bool $traitOwn = false,
    ) {
    }
}

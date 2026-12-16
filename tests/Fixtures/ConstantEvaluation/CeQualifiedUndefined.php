<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/**
 * Names that end like a built-in constant but are qualified or relative: PHP reads them in their
 * namespace only, with no fallback to the built-in, and throws an Error since nothing declares them.
 */
final class CeQualifiedUndefined
{
    public const FULLY = \Nope\PHP_INT_MAX;
    public const RELATIVE = namespace\NAN;
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Qualified names of the constants that tests/Fixtures/GlobalConstants.php declares in the namespace Sub. */
final class CeQualifiedDeclared
{
    public const QUALIFIED = Sub\M_PI;
}

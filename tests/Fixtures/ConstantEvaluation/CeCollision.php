<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** "Trait method ... has not been applied ..., because of collision": fatal error. */
final class CeCollision
{
    use CeCollisionA;
    use CeCollisionB;

    public const A = 1;
}

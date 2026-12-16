<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Both traits supply the same method of one trait: PHP binds it once. */
final class CeDiamond
{
    use CeDiamondA;
    use CeDiamondB;

    public const A = 1;
}

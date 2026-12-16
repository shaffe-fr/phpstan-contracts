<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;
final class CeCycleB
{
    public const Y = CeCycleA::X;
}

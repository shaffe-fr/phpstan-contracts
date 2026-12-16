<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;
/** PHP throws "Cannot declare self-referencing constant" when it evaluates X or S. */
final class CeCycleA
{
    public const X = CeCycleB::Y;
    public const S = self::S;
}

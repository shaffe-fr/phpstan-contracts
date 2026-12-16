<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;
/** PHP converts the array to 'Array' with a warning. */
final class CeConcatOperand
{
    public const S = 'v' . [1];
}

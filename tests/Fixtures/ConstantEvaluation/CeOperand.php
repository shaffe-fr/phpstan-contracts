<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;
/** PHP converts the numeric string '5' to 5; the extension does not model that conversion. */
final class CeOperand
{
    public const PLUS = '5' + 1;
}

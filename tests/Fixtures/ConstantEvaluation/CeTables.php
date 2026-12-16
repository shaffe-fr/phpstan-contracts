<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantEvaluation;

/** Tables that PHPStan folded differently from PHP, read exactly now. */
final class CeTables
{
    public const array NEGATIVE = [-5 => 'a', 'b'];
    public const array PLUS = [-5 => 'a'] + [0 => 'x', 1 => 'y'];
    public const array MIXED = [-0.0, NAN, 1.5];
    public const INT_KEY = CeV::INT['x'] ?? 1;
}

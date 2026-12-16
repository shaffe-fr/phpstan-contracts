<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\ConstantNames {

/** Declarations named like built-in ones in a namespace, and constants whose names differ only in case: PHP includes the file. */
final class CnNamespaced
{
    public const A = 1;
}

final class Directory
{
}

function str_rot13(string $s): string
{
    return $s;
}

const SORT_NATURAL = 0;
const CN_CASE = 1;
const cn_case = 2;

}

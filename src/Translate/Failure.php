<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * What a refusal of {@see ConstantEvaluator} means for the check of a file that PHP compiles and includes.
 *
 * The class is the worst case over the supported PHP versions, so it does not depend on the PHP that runs PHPStan.
 */
enum Failure
{
    /** PHP fails only when it evaluates the member at run time: it never folds an operation that throws or warns. */
    case RunTime;

    /** PHP can stop the whole file, while it compiles it or while it includes it. */
    case CompileTime;

    /** The extension does not model the construct, so it cannot tell when PHP fails on it. */
    case Conservative;
}

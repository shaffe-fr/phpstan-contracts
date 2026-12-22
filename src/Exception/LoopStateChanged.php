<?php

declare(strict_types=1);

namespace PhpstanContracts\Exception;

use RuntimeException;

/**
 * The body of a loop leaves a variable with another type than the one the arbitrary iteration started with, such as
 * `$out = []` that becomes a list. {@see \PhpstanContracts\Translate\Induction} has the new type: the method is encoded again.
 */
final class LoopStateChanged extends RuntimeException
{
}

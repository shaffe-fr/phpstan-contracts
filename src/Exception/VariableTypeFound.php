<?php

declare(strict_types=1);

namespace PhpstanContracts\Exception;

use RuntimeException;

/**
 * A variable that starts as `null` receives its first other value, which gives it its type.
 * {@see \PhpstanContracts\Translate\NullVariables} has the type: the method is encoded again.
 */
final class VariableTypeFound extends RuntimeException
{
}

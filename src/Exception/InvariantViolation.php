<?php

declare(strict_types=1);

namespace PhpstanContracts\Exception;

use LogicException;

/**
 * A bug check of the extension failed, such as a platform value read outside the encoding of a
 * platform. It is never turned into a refusal: every broad `catch` of the translation rethrows it first,
 * so it reaches PHPStan, which reports an internal error for the file instead of a verdict.
 */
final class InvariantViolation extends LogicException
{
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Rule;

/**
 * Whether the PHP that runs PHPStan has the numbers the proofs assume: 64-bit integers and the
 * IEEE 754 binary64 floats of the float constants. The proofs compute with the integers and floats of
 * the analysing PHP, and they model both as 64-bit, so another build would give wrong values.
 *
 * The decision is a pure function, so a unit test covers the 32-bit and non-IEEE cases that no CI job
 * can run.
 */
final class HostNumbers
{
    public const INT = 'int';

    public const FLOAT = 'float';

    /**
     * Null when the numbers are the standard ones, `int` when the integers are not 8 bytes, `float` when
     * a float constant is not its binary64 value.
     *
     * @return self::INT|self::FLOAT|null
     */
    public static function problem(int $intSize, int $floatDig, float $epsilon, float $max, float $min): ?string
    {
        if ($intSize !== 8) {
            return self::INT;
        }
        if ($floatDig !== 15 || $epsilon !== 2.220446049250313E-16 || $max !== 1.7976931348623157E+308 || $min !== 2.2250738585072014E-308) {
            return self::FLOAT;
        }

        return null;
    }

    /**
     * The message of a problem, for a method that has a contract.
     *
     * @param self::INT|self::FLOAT $problem
     */
    public static function message(string $problem, int $intSize): string
    {
        if ($problem === self::INT) {
            return sprintf(
                'The extension needs a 64-bit PHP to run PHPStan: this PHP has %d-byte integers, and the proofs compute with PHP\'s own integers. Run PHPStan with a 64-bit PHP.',
                $intSize,
            );
        }

        return 'The extension needs a PHP whose floats are standard 64-bit doubles (IEEE 754) to run PHPStan: the float constants of this PHP (PHP_FLOAT_DIG, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN) have other values, and the proofs compute with PHP\'s own floats. Run PHPStan with a standard 64-bit PHP.';
    }
}

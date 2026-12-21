<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Term;

/**
 * `_php_math_round()` of php-src 8.4 and 8.5 (ext/standard/math.c) for the default mode, PHP_ROUND_HALF_UP,
 * and a precision from 0 to 15, operation by operation in binary64. The code is the same from 8.4.0 to 8.5.14,
 * apart from the early return of php-src #22461 (8.4.26 and 8.5.11), which `$keepsIntegral` stands for.
 */
final class PhpRound
{
    public const MAX_PLACES = 15;

    /**
     * @param Term $value a float
     * @param Term $keepsIntegral whether an integral value is returned as it is when `$places` is 0
     */
    public static function term(Term $value, int $places, Term $keepsIntegral): Term
    {
        $exponent = Smt::floatLiteral((float) (10 ** $places));
        $one = Smt::floatLiteral(1.0);
        // With a precision of 0 the exponent is 1.0, and PHP divides and multiplies by it: both are exact.
        $scale = static fn (Term $x): Term => $places > 0 ? Smt::fpArithmetic('mul', $x, $exponent) : Smt::fpArithmetic('div', $x, $exponent);
        $unscale = static fn (Term $x): Term => $places > 0 ? Smt::fpArithmetic('div', $x, $exponent) : Smt::fpArithmetic('mul', $x, $exponent);
        // copysign() reads the sign bit, so -0.0 counts as negative.
        $copysign = static fn (float $magnitude, Term $sign): Term => Smt::ite(Smt::fpIs('fp.isNegative', $sign), Smt::floatLiteral(-$magnitude), Smt::floatLiteral($magnitude));

        $scaled = $scale($value);
        $positive = Smt::fpCompare('fp.geq', $value, Smt::floatLiteral(0.0));
        $integral = Smt::ite($positive, Smt::fpRound('RTN', $scaled), Smt::fpRound('RTP', $scaled));
        $next = Smt::ite($positive, Smt::fpArithmetic('add', $integral, $one), Smt::fpArithmetic('sub', $integral, $one));
        $corrected = Smt::ite(Smt::fpCompare('fp.eq', $unscale($next), $value), $next, $integral);
        $edge = Smt::fpUnary('fp.abs', $unscale(Smt::fpArithmetic('add', $corrected, $copysign(0.5, $corrected))));
        $rounded = Smt::ite(
            Smt::fpCompare('fp.geq', Smt::fpUnary('fp.abs', $value), $edge),
            Smt::fpArithmetic('add', $corrected, $copysign(1.0, $corrected)),
            $corrected,
        );
        $result = Smt::ite(
            Smt::fpCompare('fp.geq', Smt::fpUnary('fp.abs', $corrected), Smt::floatLiteral(1e16)),
            $value,
            $unscale($rounded),
        );

        $untouched = Smt::any(Smt::fpIs('fp.isNaN', $value), Smt::fpIs('fp.isInfinite', $value), Smt::fpIs('fp.isZero', $value));
        if ($places === 0) {
            $untouched = Smt::any($untouched, Smt::all($keepsIntegral, Smt::fpCompare('fp.eq', Smt::fpRound('RTZ', $value), $value)));
        }

        return Smt::ite($untouched, $value, $result);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Term;

/**
 * `_php_math_round()` of ext/standard/math.c for the default mode, PHP_ROUND_HALF_UP, operation by operation in
 * binary64. The code of every release from 8.3.0 to 8.3.38, 8.4.29 and 8.5.14 is one of three algorithms:
 *
 * - {@see self::PHP83}: PHP 8.3, which first rounds the value to 15 significant digits;
 * - {@see self::PHP84}: PHP 8.4.0 to 8.4.25 and 8.5.0 to 8.5.10, which corrects the error of the scaling instead;
 * - {@see self::PHP84_FIXED}: from PHP 8.4.26 and 8.5.11 on, which also returns an integral value as it is when
 *   the precision is 0 (php-src #22461).
 */
final class PhpRound
{
    public const PHP83 = 0;
    public const PHP84 = 1;
    public const PHP84_FIXED = 2;

    /** The precision up to which the algorithm of PHP 8.4 is modelled. */
    public const MAX_PLACES = 15;

    /**
     * The precision up to which the algorithm of PHP 8.3 is modelled: for a value below 1e-8, PHP 8.3 computes
     * log10() and pow() of the C library, and its result does not depend on them only up to this precision.
     */
    public const MAX_PLACES_83 = 7;

    /** The first PHP_VERSION_ID outside the releases whose algorithm is known: 8.6 is not released. */
    public const UNKNOWN_FROM = 80600;

    /**
     * The algorithms of the PHP versions from `$min` to `$max`, or null when a version of the range has an algorithm
     * that is not known. A later patch release of 8.3, 8.4 or 8.5 is assumed to keep the algorithm of the latest one.
     *
     * @return non-empty-list<self::PHP*>|null
     */
    public static function algorithms(?int $min, ?int $max): ?array
    {
        if ($min === null || $max === null || $min < 80300 || $max >= self::UNKNOWN_FROM) {
            return null;
        }
        $overlaps = static fn (int $from, int $to): bool => $min <= $to && $max >= $from;
        $algorithms = [];
        if ($overlaps(80300, 80399)) {
            $algorithms[] = self::PHP83;
        }
        if ($overlaps(80400, 80425) || $overlaps(80500, 80510)) {
            $algorithms[] = self::PHP84;
        }
        if ($overlaps(80426, 80499) || $overlaps(80511, 80599)) {
            $algorithms[] = self::PHP84_FIXED;
        }

        return $algorithms === [] ? null : $algorithms;
    }

    /**
     * A fact about the result of round() with a precision of 0, which Z3 does not derive fast from the operations:
     * floor(v) <= round(v) <= ceil(v). It holds for the algorithms of 8.4 and 8.5, below 2^52 for the one before php-src
     * #22461, whose rounding of 2^52 + 2 gives 2^52 + 4; SemanticsTest proves it for each with Z3. Z3 does not settle it for
     * the algorithm of 8.3 in two minutes, so it is not stated for it. Null when there is no such fact.
     *
     * @param non-empty-list<self::PHP*> $algorithms
     */
    public static function bounds(Term $value, Term $rounded, int $places, array $algorithms): ?Term
    {
        if ($places !== 0 || in_array(self::PHP83, $algorithms, true)) {
            return null;
        }
        $within = Smt::all(
            Smt::fpCompare('fp.leq', Smt::fpRound('RTN', $value), $rounded),
            Smt::fpCompare('fp.leq', $rounded, Smt::fpRound('RTP', $value)),
        );
        $holds = Smt::fpIs('fp.isNaN', $value);
        if (in_array(self::PHP84, $algorithms, true)) {
            $holds = Smt::any($holds, Smt::not(Smt::fpCompare('fp.lt', Smt::fpUnary('fp.abs', $value), Smt::floatLiteral(4503599627370496.0))));
        }

        return Smt::any($holds, $within);
    }

    /**
     * The PHP versions of an algorithm, for a counterexample that holds on them only.
     */
    public static function describe(int $algorithm): ?string
    {
        return match ($algorithm) {
            self::PHP83 => 'PHP 8.3',
            self::PHP84 => 'PHP 8.4.0 to 8.4.25 or 8.5.0 to 8.5.10',
            self::PHP84_FIXED => 'PHP 8.4.26 and later or 8.5.11 and later',
            default => null,
        };
    }

    /**
     * @param Term $value a float
     * @param self::PHP* $algorithm
     */
    public static function term(int $algorithm, Term $value, int $places): Term
    {
        return $algorithm === self::PHP83 ? self::php83($value, $places) : self::php84($value, $places, $algorithm === self::PHP84_FIXED);
    }

    /**
     * PHP 8.3. `php_intlog10abs()` is a binary search in the powers of ten from 1e-8 to 1e22, which is the largest
     * of them that is not above the value; outside them it calls log10(), whose result never matters here: a value
     * above 1e22 is returned as it is, and a value below 1e-8 rounds to a zero of its sign up to 7 places.
     */
    private static function php83(Term $value, int $places): Term
    {
        $power = static fn (int $exponent): Term => Smt::floatLiteral((float) ('1e' . $exponent));
        $helper = static fn (Term $x): Term => Smt::ite(
            Smt::fpCompare('fp.geq', $x, Smt::floatLiteral(0.0)),
            Smt::fpRound('RTN', Smt::fpArithmetic('add', $x, Smt::floatLiteral(0.5))),
            Smt::fpRound('RTP', Smt::fpArithmetic('sub', $x, Smt::floatLiteral(0.5))),
        );
        $absolute = Smt::fpUnary('fp.abs', $value);
        $f1 = $power($places);

        // The value is first rounded to 15 significant digits when 14 - log10 is above the precision and below it + 15.
        $lowest = -$places;
        $highest = 13 - $places;
        $preround = Smt::all(
            Smt::fpCompare('fp.geq', $absolute, $power($lowest)),
            Smt::fpCompare('fp.lt', $absolute, $power($highest + 1)),
        );
        // log10 is $lowest + n in the n-th decade of that range: scale by 10^(14 - log10), then back by 10^(14 - log10 - places).
        // One product and one quotient by a factor that the decade picks: measured faster in Z3 than one pair of constants per decade.
        $scaleUp = $power(14 - $highest);
        $scaleDown = $power(14 - $highest - $places);
        for ($log = $highest - 1; $log >= $lowest; --$log) {
            $below = Smt::fpCompare('fp.lt', $absolute, $power($log + 1));
            $scaleUp = Smt::ite($below, $power(14 - $log), $scaleUp);
            $scaleDown = Smt::ite($below, $power(14 - $log - $places), $scaleDown);
        }
        $prerounded = Smt::fpArithmetic('div', $helper(Smt::fpArithmetic('mul', $value, $scaleUp)), $scaleDown);

        $scaled = Smt::fpArithmetic('mul', $value, $f1);
        $tmp = Smt::ite($preround, $prerounded, $scaled);
        $rounded = $helper($tmp);
        $result = $places > 0 ? Smt::fpArithmetic('div', $rounded, $f1) : Smt::fpArithmetic('mul', $rounded, $f1);
        // Beyond 1e15 the scaled value has no fraction: PHP returns the value as it is.
        $beyond = Smt::all(Smt::not($preround), Smt::fpCompare('fp.geq', Smt::fpUnary('fp.abs', $scaled), Smt::floatLiteral(1e15)));

        return Smt::ite(Smt::any(self::untouched($value), $beyond), $value, $result);
    }

    /**
     * PHP 8.4 and 8.5, with or without the early return of php-src #22461 for an integral value with precision 0.
     */
    private static function php84(Term $value, int $places, bool $keepsIntegral): Term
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

        $untouched = self::untouched($value);
        if ($places === 0 && $keepsIntegral) {
            $untouched = Smt::any($untouched, Smt::fpCompare('fp.eq', Smt::fpRound('RTZ', $value), $value));
        }

        return Smt::ite($untouched, $value, $result);
    }

    /** NaN, the infinities and the zeros are returned as they are, by every version. */
    private static function untouched(Term $value): Term
    {
        return Smt::any(Smt::fpIs('fp.isNaN', $value), Smt::fpIs('fp.isInfinite', $value), Smt::fpIs('fp.isZero', $value));
    }
}

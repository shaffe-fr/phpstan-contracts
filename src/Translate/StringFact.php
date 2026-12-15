<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Term;

/**
 * A property of the bytes of a string that a PHPStan accessory type states, such as `lowercase-string`.
 * The type `non-empty-string` is not here: it is the `nonEmpty` flag of {@see VarSpec}.
 */
enum StringFact
{
    case NonFalsy;
    case Lowercase;
    case Uppercase;
    case Numeric;
    case DecimalInt;
    case NonDecimalInt;

    public function holds(Term $string): Term
    {
        return match ($this) {
            self::NonFalsy => Smt::all(
                Smt::compare('>', Smt::length($string), Smt::int(0)),
                Smt::not(Smt::eq($string, Smt::stringLiteral('0'))),
            ),
            self::Lowercase => Smt::hasNoByteBetween($string, 'A', 'Z'),
            self::Uppercase => Smt::hasNoByteBetween($string, 'a', 'z'),
            self::Numeric => Smt::isNumericString($string),
            self::DecimalInt => Smt::isIntLike($string),
            self::NonDecimalInt => Smt::not(Smt::isIntLike($string)),
        };
    }
}

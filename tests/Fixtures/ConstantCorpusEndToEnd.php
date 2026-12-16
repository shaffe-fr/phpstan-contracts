<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

enum CorpusBacked: string
{
    case A = 'a';
    case B = 'b';
}

/** One initializer per production family of the constant evaluator, read by {@see ConstantCorpusEndToEnd}. */
final class CorpusValues
{
    public const TABLE = [-5 => 'a', 'b', '7' => 'c', 'd'];
    public const PLUS = [1, 2] + [5 => 3, 0 => 9];
    public const SPREAD = [...[5 => 'x'], ...['k' => 'y']];
    public const INT = 5;
    public const INT_MODULO = PHP_INT_MIN % -1;
    public const SHIFT = 1 << 62;
    public const OVERFLOW = PHP_INT_MAX + 1;
    public const INT_DIVISION = 6 / 2;
    public const FLOAT_DIVISION = 7 / 2;
    public const POWER = (-3) ** 3;
    public const FLOAT_SUM = 0.1 + 0.2;
    public const NEGATIVE_ZERO = -0.0;
    public const NOT_A_NUMBER = NAN;
    public const INFINITY = -INF;
    public const MATH_CONSTANT = M_SQRT2;
    public const BIG_HEX = 0x8000000000000000;
    public const LONG_BINARY = 0b1111111111111111111111111111111111111111111111111111111111111111;
    public const OCTAL = 0o777;
    public const NUL_BYTE = "a\0b";
    public const CONCAT = 'v' . 5 . true . null . false;
    public const HEREDOC = <<<TXT
          a
            b
          TXT;
    public const TERNARY = self::SHIFT > 0 ? 'positive' : 'negative';
    public const SHORT_TERNARY = '' ?: 'empty';
    public const COALESCE = self::TABLE[99] ?? 'none';
    public const KEY_AFTER_NEGATIVE = self::TABLE[-4];
    public const NUMERIC_STRING_KEY = self::TABLE[7];
    public const NEXT_KEY = self::TABLE[8];
    public const PLUS_KEEPS_LEFT = self::PLUS[0];
    public const PLUS_ADDS_MISSING = self::PLUS[5];
    public const SPREAD_RENUMBERS = self::SPREAD[0];
    public const CASE_VALUE = CorpusBacked::B->value;
    public const CASE_NAME = CorpusBacked::B->name;
    public const IDENTITY = [1, 2] === [1, 2];
    public const KEY_ORDER = ['a' => 1, 'b' => 2] === ['b' => 2, 'a' => 1];
    public const LOOSE = '1e3' == '1000';
    public const SPACESHIP = 'a' <=> 'b';
    public const XOR = true xor true;
    public const float WIDENED = self::INT;
}

/**
 * Each constant of {@see CorpusValues} returned with a postcondition PHP holds (proven) and one PHP refutes
 * (refuted): the path from the evaluated value to the SMT literal. ConstantCorpusRuleTest checks both
 * against PHP itself.
 */
final class ConstantCorpusEndToEnd
{
    #[Ensures('$result === 0')]
    public static function intModulo(): int
    {
        return CorpusValues::INT_MODULO;
    }

    #[Ensures('$result === -1')]
    public static function intModuloRefuted(): int
    {
        return CorpusValues::INT_MODULO;
    }

    #[Ensures('$result === 4611686018427387904')]
    public static function shift(): int
    {
        return CorpusValues::SHIFT;
    }

    #[Ensures('$result === 4611686018427387903')]
    public static function shiftRefuted(): int
    {
        return CorpusValues::SHIFT;
    }

    #[Ensures('$result === 9.2233720368547758E+18')]
    public static function overflow(): float
    {
        return CorpusValues::OVERFLOW;
    }

    #[Ensures('$result === 9.2233720368547748E+18')]
    public static function overflowRefuted(): float
    {
        return CorpusValues::OVERFLOW;
    }

    #[Ensures('$result === 3')]
    public static function intDivision(): int
    {
        return CorpusValues::INT_DIVISION;
    }

    #[Ensures('$result === 2')]
    public static function intDivisionRefuted(): int
    {
        return CorpusValues::INT_DIVISION;
    }

    #[Ensures('$result === 3.5')]
    public static function floatDivision(): float
    {
        return CorpusValues::FLOAT_DIVISION;
    }

    #[Ensures('$result === 3.0')]
    public static function floatDivisionRefuted(): float
    {
        return CorpusValues::FLOAT_DIVISION;
    }

    #[Ensures('$result === -27')]
    public static function power(): int
    {
        return CorpusValues::POWER;
    }

    #[Ensures('$result === 27')]
    public static function powerRefuted(): int
    {
        return CorpusValues::POWER;
    }

    #[Ensures('$result === 0.30000000000000004')]
    public static function floatSum(): float
    {
        return CorpusValues::FLOAT_SUM;
    }

    #[Ensures('$result === 0.3')]
    public static function floatSumRefuted(): float
    {
        return CorpusValues::FLOAT_SUM;
    }

    #[Ensures('$result === 0.0')]
    public static function negativeZero(): float
    {
        return CorpusValues::NEGATIVE_ZERO;
    }

    #[Ensures('$result !== 0.0')]
    public static function negativeZeroRefuted(): float
    {
        return CorpusValues::NEGATIVE_ZERO;
    }

    #[Ensures('is_nan($result)')]
    public static function notANumber(): float
    {
        return CorpusValues::NOT_A_NUMBER;
    }

    #[Ensures('$result === $result')]
    public static function notANumberRefuted(): float
    {
        return CorpusValues::NOT_A_NUMBER;
    }

    #[Ensures('$result < -1.0E+308')]
    public static function infinity(): float
    {
        return CorpusValues::INFINITY;
    }

    #[Ensures('$result > 0.0')]
    public static function infinityRefuted(): float
    {
        return CorpusValues::INFINITY;
    }

    #[Ensures('$result === 1.4142135623730951')]
    public static function mathConstant(): float
    {
        return CorpusValues::MATH_CONSTANT;
    }

    #[Ensures('$result === 1.414213562373095')]
    public static function mathConstantRefuted(): float
    {
        return CorpusValues::MATH_CONSTANT;
    }

    #[Ensures('$result === 9.2233720368547758E+18')]
    public static function bigHex(): float
    {
        return CorpusValues::BIG_HEX;
    }

    #[Ensures('$result === 9.2233720368547748E+18')]
    public static function bigHexRefuted(): float
    {
        return CorpusValues::BIG_HEX;
    }

    #[Ensures('$result === 1.844674407370955E+19')]
    public static function longBinary(): float
    {
        return CorpusValues::LONG_BINARY;
    }

    #[Ensures('$result === 1.8446744073709552E+19')]
    public static function longBinaryRefuted(): float
    {
        return CorpusValues::LONG_BINARY;
    }

    #[Ensures('$result === 511')]
    public static function octal(): int
    {
        return CorpusValues::OCTAL;
    }

    #[Ensures('$result === 777')]
    public static function octalRefuted(): int
    {
        return CorpusValues::OCTAL;
    }

    #[Ensures('$result === "a\\0b"')]
    public static function nulByte(): string
    {
        return CorpusValues::NUL_BYTE;
    }

    #[Ensures('$result === "ab"')]
    public static function nulByteRefuted(): string
    {
        return CorpusValues::NUL_BYTE;
    }

    #[Ensures('$result === \'v51\'')]
    public static function concat(): string
    {
        return CorpusValues::CONCAT;
    }

    #[Ensures('$result === \'v5true\'')]
    public static function concatRefuted(): string
    {
        return CorpusValues::CONCAT;
    }

    #[Ensures('$result === "a\\n  b"')]
    public static function heredoc(): string
    {
        return CorpusValues::HEREDOC;
    }

    #[Ensures('$result === "a\\nb"')]
    public static function heredocRefuted(): string
    {
        return CorpusValues::HEREDOC;
    }

    #[Ensures('$result === \'positive\'')]
    public static function ternary(): string
    {
        return CorpusValues::TERNARY;
    }

    #[Ensures('$result === \'negative\'')]
    public static function ternaryRefuted(): string
    {
        return CorpusValues::TERNARY;
    }

    #[Ensures('$result === \'empty\'')]
    public static function shortTernary(): string
    {
        return CorpusValues::SHORT_TERNARY;
    }

    #[Ensures('$result === \'\'')]
    public static function shortTernaryRefuted(): string
    {
        return CorpusValues::SHORT_TERNARY;
    }

    #[Ensures('$result === \'none\'')]
    public static function coalesce(): string
    {
        return CorpusValues::COALESCE;
    }

    #[Ensures('$result === \'a\'')]
    public static function coalesceRefuted(): string
    {
        return CorpusValues::COALESCE;
    }

    #[Ensures('$result === \'b\'')]
    public static function keyAfterNegative(): string
    {
        return CorpusValues::KEY_AFTER_NEGATIVE;
    }

    #[Ensures('$result === \'a\'')]
    public static function keyAfterNegativeRefuted(): string
    {
        return CorpusValues::KEY_AFTER_NEGATIVE;
    }

    #[Ensures('$result === \'c\'')]
    public static function numericStringKey(): string
    {
        return CorpusValues::NUMERIC_STRING_KEY;
    }

    #[Ensures('$result === \'d\'')]
    public static function numericStringKeyRefuted(): string
    {
        return CorpusValues::NUMERIC_STRING_KEY;
    }

    #[Ensures('$result === \'d\'')]
    public static function nextKey(): string
    {
        return CorpusValues::NEXT_KEY;
    }

    #[Ensures('$result === \'c\'')]
    public static function nextKeyRefuted(): string
    {
        return CorpusValues::NEXT_KEY;
    }

    #[Ensures('$result === 1')]
    public static function plusKeepsLeft(): int
    {
        return CorpusValues::PLUS_KEEPS_LEFT;
    }

    #[Ensures('$result === 9')]
    public static function plusKeepsLeftRefuted(): int
    {
        return CorpusValues::PLUS_KEEPS_LEFT;
    }

    #[Ensures('$result === 3')]
    public static function plusAddsMissing(): int
    {
        return CorpusValues::PLUS_ADDS_MISSING;
    }

    #[Ensures('$result === 2')]
    public static function plusAddsMissingRefuted(): int
    {
        return CorpusValues::PLUS_ADDS_MISSING;
    }

    #[Ensures('$result === \'x\'')]
    public static function spreadRenumbers(): string
    {
        return CorpusValues::SPREAD_RENUMBERS;
    }

    #[Ensures('$result === \'y\'')]
    public static function spreadRenumbersRefuted(): string
    {
        return CorpusValues::SPREAD_RENUMBERS;
    }

    #[Ensures('$result === \'b\'')]
    public static function caseValue(): string
    {
        return CorpusValues::CASE_VALUE;
    }

    #[Ensures('$result === \'B\'')]
    public static function caseValueRefuted(): string
    {
        return CorpusValues::CASE_VALUE;
    }

    #[Ensures('$result === \'B\'')]
    public static function caseName(): string
    {
        return CorpusValues::CASE_NAME;
    }

    #[Ensures('$result === \'b\'')]
    public static function caseNameRefuted(): string
    {
        return CorpusValues::CASE_NAME;
    }

    #[Ensures('$result === true')]
    public static function identity(): bool
    {
        return CorpusValues::IDENTITY;
    }

    #[Ensures('$result === false')]
    public static function identityRefuted(): bool
    {
        return CorpusValues::IDENTITY;
    }

    #[Ensures('$result === false')]
    public static function keyOrder(): bool
    {
        return CorpusValues::KEY_ORDER;
    }

    #[Ensures('$result === true')]
    public static function keyOrderRefuted(): bool
    {
        return CorpusValues::KEY_ORDER;
    }

    #[Ensures('$result === true')]
    public static function loose(): bool
    {
        return CorpusValues::LOOSE;
    }

    #[Ensures('$result === false')]
    public static function looseRefuted(): bool
    {
        return CorpusValues::LOOSE;
    }

    #[Ensures('$result === -1')]
    public static function spaceship(): int
    {
        return CorpusValues::SPACESHIP;
    }

    #[Ensures('$result === 1')]
    public static function spaceshipRefuted(): int
    {
        return CorpusValues::SPACESHIP;
    }

    #[Ensures('$result === false')]
    public static function xor(): bool
    {
        return CorpusValues::XOR;
    }

    #[Ensures('$result === true')]
    public static function xorRefuted(): bool
    {
        return CorpusValues::XOR;
    }

    #[Ensures('$result === 5.0')]
    public static function widened(): float
    {
        return CorpusValues::WIDENED;
    }

    #[Ensures('$result === 4.0')]
    public static function widenedRefuted(): float
    {
        return CorpusValues::WIDENED;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;

/**
 * Unions of one sort and accessory string types: the declared type is a goal for a returned
 * value and an assumption for a parameter.
 */
final class UnionOfOneTypeFixture
{
    /** @return 'EUR'|'USD' */
    #[Pure]
    public static function currencyIsOneOfTheTwo(bool $euro): string
    {
        return $euro ? 'EUR' : 'USD';
    }

    /** @return 'EUR'|'USD' */
    #[Pure]
    public static function currencyOutsideTheTwo(bool $euro): string
    {
        return $euro ? 'EUR' : 'GBP';
    }

    /** @return 'EUR' */
    #[Pure]
    public static function aSingleStringConstant(): string
    {
        return 'EUR';
    }

    /** @return 'EUR' */
    #[Pure]
    public static function aSingleStringConstantViolated(): string
    {
        return 'USD';
    }

    /** @return int<0, 10>|int<20, 30> */
    #[Requires('$x >= 0 && $x <= 10')]
    public static function inTheFirstRange(int $x): int
    {
        return $x;
    }

    /**
     * @param int<0, 30> $x
     * @return int<0, 10>|int<20, 30>
     */
    #[Pure]
    public static function fallsBetweenTheRanges(int $x): int
    {
        return $x;
    }

    /** @return 1|2|3 */
    #[Pure]
    public static function constantInts(bool $first): int
    {
        return $first ? 1 : 3;
    }

    /** @return 1|2|3 */
    #[Pure]
    public static function constantIntsViolated(bool $first): int
    {
        return $first ? 1 : 4;
    }

    /**
     * @param 'kg'|'g' $unit
     */
    #[Ensures('$result === 1 || $result === 2')]
    public static function aParameterOfConstantStrings(string $unit): int
    {
        return strlen($unit);
    }

    /**
     * @param 'kg'|'g'|'lbs' $unit
     */
    #[Ensures('$result === 1 || $result === 2')]
    public static function aParameterOfConstantStringsTooWide(string $unit): int
    {
        return strlen($unit);
    }

    /**
     * @param int<0, 10>|int<20, 30> $x
     */
    #[Ensures('$result !== 15')]
    public static function aParameterOfTwoRanges(int $x): int
    {
        return $x;
    }

    /** @return Suit::Hearts|Suit::Spades */
    #[Pure]
    public static function twoCases(bool $red): Suit
    {
        return $red ? Suit::Hearts : Suit::Spades;
    }

    /** @return Suit::Hearts|Suit::Spades */
    #[Pure]
    public static function twoCasesViolated(bool $red): Suit
    {
        return $red ? Suit::Hearts : Suit::Clubs;
    }

    /** @return Suit::Hearts */
    #[Pure]
    public static function oneCaseViolated(): Suit
    {
        return Suit::Clubs;
    }

    /**
     * @param Suit::Hearts|Suit::Spades $suit
     */
    #[Ensures('$result !== 2')]
    public static function aParameterOfTwoCases(Suit $suit): int
    {
        return match ($suit) {
            Suit::Hearts => 0,
            Suit::Spades => 1,
            Suit::Clubs => 2,
        };
    }

    /** @return true */
    #[Pure]
    public static function trueConstant(): bool
    {
        return true;
    }

    /** @return true */
    #[Pure]
    public static function trueConstantViolated(bool $b): bool
    {
        return $b;
    }

    /** @return non-falsy-string */
    #[Pure]
    public static function nonFalsyProven(): string
    {
        return 'a0';
    }

    /** @return non-falsy-string */
    #[Pure]
    public static function nonFalsyViolated(): string
    {
        return '0';
    }

    /** @param non-falsy-string $s */
    #[Ensures('$result !== "0"')]
    public static function nonFalsyIsAssumed(string $s): string
    {
        return $s;
    }

    /** @return lowercase-string */
    #[Pure]
    public static function lowercaseProven(): string
    {
        return 'abc-1';
    }

    /** @return lowercase-string */
    #[Pure]
    public static function lowercaseViolated(string $s): string
    {
        return $s;
    }

    /**
     * @param lowercase-string $s
     * @return lowercase-string
     */
    #[Pure]
    public static function lowercaseIsAssumed(string $s): string
    {
        return $s . 'x';
    }

    /** @return uppercase-string */
    #[Pure]
    public static function uppercaseProven(): string
    {
        return 'ABC-1';
    }

    /** @return uppercase-string */
    #[Pure]
    public static function uppercaseViolated(): string
    {
        return 'Abc';
    }

    /** @return numeric-string */
    #[Pure]
    public static function numericProven(): string
    {
        return ' 1.5e3 ';
    }

    /** @return numeric-string */
    #[Pure]
    public static function numericViolated(): string
    {
        return '1x';
    }

    /**
     * @param numeric-string $s
     */
    #[Ensures('strlen($result) >= 1')]
    public static function numericIsAssumed(string $s): string
    {
        return $s;
    }

    /** @return decimal-int-string */
    #[Pure]
    public static function decimalIntProven(): string
    {
        return '-42';
    }

    /** @return decimal-int-string */
    #[Pure]
    public static function decimalIntViolated(): string
    {
        return '042';
    }

    /** @return non-decimal-int-string */
    #[Pure]
    public static function nonDecimalIntProven(): string
    {
        return '042';
    }

    /** @return non-decimal-int-string */
    #[Pure]
    public static function nonDecimalIntViolated(): string
    {
        return '42';
    }

    /** @return 1.5 */
    #[Pure]
    public static function floatLiteralIsRejected(): float
    {
        return 1.5;
    }

    /** @return literal-string */
    #[Pure]
    public static function literalStringIsRejected(): string
    {
        return 'a';
    }

    /** @param non-falsy-string $s */
    #[Ensures('$result !== "0"')]
    public static function nonFalsyIsAssumedWithoutOtherFacts(string $s): string
    {
        return $s;
    }

    /** @param uppercase-string $s */
    #[Ensures('$result !== "a"')]
    public static function uppercaseIsAssumed(string $s): string
    {
        return $s;
    }

    /** @param numeric-string $s */
    #[Ensures('$result !== "e"')]
    public static function numericExcludesWhatIsNotNumeric(string $s): string
    {
        return $s;
    }

    /** @param decimal-int-string $s */
    #[Ensures('$result !== "01"')]
    public static function decimalIntIsAssumed(string $s): string
    {
        return $s;
    }

    /** @param non-decimal-int-string $s */
    #[Ensures('$result !== "42"')]
    public static function nonDecimalIntIsAssumed(string $s): string
    {
        return $s;
    }

    /** @return non-empty-lowercase-string */
    #[Pure]
    public static function nonEmptyLowercaseProven(): string
    {
        return 'abc';
    }

    /** @return non-empty-lowercase-string */
    #[Pure]
    public static function nonEmptyLowercaseEmpty(): string
    {
        return '';
    }

    /** @return non-empty-lowercase-string */
    #[Pure]
    public static function nonEmptyLowercaseUpper(): string
    {
        return 'Abc';
    }

    #[Pure]
    public static function holderOfAKnownCurrency(bool $euro): CurrencyHolder
    {
        return new CurrencyHolder($euro ? 'EUR' : 'USD');
    }

    #[Pure]
    public static function holderOfAnyCurrency(string $code): CurrencyHolder
    {
        return new CurrencyHolder($code);
    }

    #[Pure]
    public static function holderOfALiteralString(): LiteralHolder
    {
        return new LiteralHolder('a');
    }

    /** @return ('EUR'|'USD')|null */
    #[Pure]
    public static function nullableCurrencyProven(bool $euro): ?string
    {
        return $euro ? 'EUR' : null;
    }

    /** @return ('EUR'|'USD')|null */
    #[Pure]
    public static function nullableCurrencyViolated(bool $euro): ?string
    {
        return $euro ? 'GBP' : null;
    }

    /** @return list<'a'|'b'> */
    #[Pure]
    public static function listOfLettersProven(): array
    {
        return ['a', 'b', 'a'];
    }

    /** @return list<'a'|'b'> */
    #[Pure]
    public static function listOfLettersViolated(): array
    {
        return ['a', 'c'];
    }

    /** @return 0.0|1.0 */
    #[Pure]
    public static function floatLiteralUnionIsRejected(bool $one): float
    {
        return $one ? 1.0 : 0.0;
    }

    /** @return list<0.0|1.0> */
    #[Pure]
    public static function listOfFloatLiteralsIsRejected(): array
    {
        return [1.0];
    }

    /** @param int|Suit $x */
    #[Pure]
    public static function aClassAndAnIntIsRejected(int|Suit $x): int
    {
        return 0;
    }

    /** @param class-string|Suit $x */
    #[Pure]
    public static function aClassStringAndAClassIsRejected(string|Suit $x): int
    {
        return 0;
    }
}

final readonly class CurrencyHolder
{
    public function __construct(
        /** @var 'EUR'|'USD' */
        public string $code,
    ) {
    }
}

final readonly class LiteralHolder
{
    public function __construct(
        /** @var literal-string */
        public string $text,
    ) {
    }
}

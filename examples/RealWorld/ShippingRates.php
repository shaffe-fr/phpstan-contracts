<?php
declare(strict_types=1);
namespace PhpstanContracts\Examples\RealWorld;
use PhpstanContracts\Attribute\Ensures;
final class ShippingRates
{
    private const int DEFAULT_CENTS = 990;
    /**
     * The ?? supplies the rate of a country the table does not list.
     *
     * @param array<string, int<0, 100000>> $rates Rate in cents by country code.
     */
    #[Ensures('$result >= 0 && $result <= 100000')]
    public static function rateFor(array $rates, string $country): int
    {
        return $rates[$country] ?? self::DEFAULT_CENTS;
    }
    /**
     * Nothing guarantees that the country is in the table.
     *
     * @param array<string, int<0, 100000>> $rates Rate in cents by country code.
     */
    #[Ensures('$result >= 0')]
    public static function rateForBroken(array $rates, string $country): int
    {
        return $rates[$country];
    }
    /**
     * @param array<string, int<0, 100000>> $rates Rate in cents by country code.
     */
    public static function firstMatch(array $rates, string $country): int|false
    {
        if (isset($rates[$country])) {
            return $rates[$country];
        }
        return false;
    }
    /**
     * The caller narrows int|false with === false before it uses the rate.
     *
     * @param array<string, int<0, 100000>> $rates Rate in cents by country code.
     */
    #[Ensures('$result >= 0 && $result <= 100000')]
    public static function rateOrDefault(array $rates, string $country): int
    {
        $rate = self::firstMatch($rates, $country);
        if ($rate === false) {
            return self::DEFAULT_CENTS;
        }
        return $rate;
    }
}

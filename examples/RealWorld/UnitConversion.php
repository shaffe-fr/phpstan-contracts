<?php
declare(strict_types=1);
namespace PhpstanContracts\Examples\RealWorld;
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;
final class UnitConversion
{
    private const array FACTORS = ['g' => 0.001, 'kg' => 1.0, 'lb' => 0.45359237];
    /**
     * A lookup in a constant table: the PHPDoc lists the units the table knows.
     *
     * @param 'g'|'kg'|'lb' $unit
     */
    #[Requires('is_finite($amount)')]
    #[Ensures('implies($unit === "kg", $result === $amount)')]
    public static function toKilograms(float $amount, string $unit): float
    {
        return $amount * self::FACTORS[$unit];
    }
    /**
     * The PHPDoc lists a unit the table does not know, so the read can miss.
     *
     * @param 'g'|'kg'|'lb'|'oz' $unit
     */
    #[Requires('is_finite($amount)')]
    #[Ensures('implies($unit === "kg", $result === $amount)')]
    public static function toKilogramsBroken(float $amount, string $unit): float
    {
        return $amount * self::FACTORS[$unit];
    }
    /**
     * A result with floats and a string: the values of the array are a union.
     *
     * @return array<string, float|string>
     */
    #[Ensures('count($result) === 3')]
    #[Ensures('is_float($result["kg"])')]
    #[Ensures('$result["unit"] === "kg"')]
    public static function summary(float $kilograms): array
    {
        return ['kg' => $kilograms, 'lb' => $kilograms / 0.45359237, 'unit' => 'kg'];
    }
    /**
     * The label may be "0": PHP stores the key "0" as the int 0, so the result is no longer an array<string, ...>.
     *
     * @return array<string, float|string>
     */
    #[Pure]
    public static function summaryBroken(float $kilograms, string $label): array
    {
        $result = ['kg' => $kilograms, 'unit' => 'kg'];
        $result[$label] = $kilograms / 0.45359237;
        return $result;
    }
}

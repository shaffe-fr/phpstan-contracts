<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * array{T, T}: a list of exactly that many elements of one type, as a value a method returns.
 */
final class ListShapeFixture
{
    /**
     * @return array{?string, ?string}
     */
    #[Ensures('count($result) === 2')]
    #[Ensures('$result[0] === $given')]
    public static function split(?string $given, ?string $surname): array
    {
        return [$given, $surname];
    }

    /**
     * The length of the shape a called method returns is known.
     */
    #[Ensures('$result === "none"')]
    public static function readingPastTheEnd(?string $given, ?string $surname): string
    {
        $pair = self::split($given, $surname);

        return $pair[2] ?? 'none';
    }

    /**
     * @return array{int, int}
     */
    #[Pure]
    public static function tooShort(int $a): array
    {
        return [$a];
    }

    /**
     * PHPStan accepts for array{int, int} an array with a third key, or with its keys in another order.
     *
     * @param array{int<0, 100>, int<0, 100>} $pair
     */
    #[Ensures('$result >= 0 && $result <= 200')]
    public static function asAnInput(array $pair): int
    {
        return $pair[0] + $pair[1];
    }

    /**
     * @return array{int, string}
     */
    #[Pure]
    public static function twoTypes(int $a, string $b): array
    {
        return [$a, $b];
    }

    /**
     * @param array{0: int, 1?: int} $pair
     */
    #[Pure]
    public static function optionalElement(array $pair): int
    {
        return 1;
    }
}
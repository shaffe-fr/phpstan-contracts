<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * array{T, T}: a list of exactly that many elements of one type.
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
     * @param array{int<0, 100>, int<0, 100>} $pair
     */
    #[Ensures('$result >= 0 && $result <= 200')]
    public static function sum(array $pair): int
    {
        return $pair[0] + $pair[1];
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
     * @param array{int<0, 100>, int<0, 100>} $pair
     */
    #[Ensures('$result === 0')]
    public static function readingPastTheEnd(array $pair): int
    {
        return $pair[2] ?? 0;
    }

    /**
     * @param array{int, string} $pair
     */
    #[Pure]
    public static function twoTypes(array $pair): int
    {
        return 1;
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
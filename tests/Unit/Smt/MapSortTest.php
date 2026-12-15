<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Smt;

use LogicException;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PHPUnit\Framework\TestCase;

final class MapSortTest extends TestCase
{
    public function testAMapIsNamedAfterItsKeyAndValueSorts(): void
    {
        self::assertSame('Map_S_Int', Sort::map(Sort::string(), Sort::int())->smt);
        self::assertSame('Map_I_Opt_String', Sort::map(Sort::int(), Sort::nullable(Sort::string()))->smt);
        self::assertSame(SortKind::Map, Sort::map(Sort::string(), Sort::int())->kind);
    }

    public function testMapsWithTheSameKeyAndValueSortsAreTheSameSortAndTheKeySortTellsThemApart(): void
    {
        self::assertTrue(Sort::map(Sort::string(), Sort::float())->equals(Sort::map(Sort::string(), Sort::float())));
        self::assertFalse(Sort::map(Sort::string(), Sort::int())->equals(Sort::map(Sort::int(), Sort::int())));
        self::assertFalse(Sort::map(Sort::string(), Sort::int())->equals(Sort::list(Sort::int())));
    }

    public function testAMapIsDescribedAsThePhpDocTypeAndIsAnArray(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        self::assertSame('array<string, int>', $map->describe());
        self::assertSame('?array<int, float>', Sort::nullable(Sort::map(Sort::int(), Sort::float()))->describe());
        self::assertTrue($map->isMap());
        self::assertTrue($map->isArrayLike());
        self::assertTrue(Sort::nullable($map)->isArrayLike());
        self::assertFalse($map->isList());
    }

    public function testAMapOfNullableValuesHoldsNullButAMapOfNullLiteralsCannotBeDeclared(): void
    {
        self::assertFalse(Sort::map(Sort::string(), Sort::nullable(Sort::int()))->containsNull());
        self::assertTrue(Sort::map(Sort::string(), Sort::null())->containsNull());
    }

    public function testAMapContainsAFloatWhenItsValuesDo(): void
    {
        self::assertTrue(Sort::map(Sort::string(), Sort::float())->containsFloat());
        self::assertTrue(Sort::nullable(Sort::map(Sort::int(), Sort::nullable(Sort::float())))->containsFloat());
        self::assertFalse(Sort::map(Sort::string(), Sort::int())->containsFloat());
    }

    public function testAKeyIsAnIntOrAString(): void
    {
        $this->expectException(LogicException::class);
        Sort::map(Sort::float(), Sort::int());
    }

    public function testTermsReadTheCountTheKeysThePositionsAndTheValues(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $m = Smt::symbol('m', $map);
        $k = Smt::symbol('k', Sort::string());

        self::assertSame('(Map_S_Int_len m)', Smt::mapLength($m)->smt);
        self::assertSame('(select (Map_S_Int_keys m) 3)', Smt::mapKeyAt($m, Smt::int(3))->smt);
        self::assertSame('(select (Map_S_Int_pos m) k)', Smt::mapPosition($m, $k)->smt);
        self::assertSame('(select (Map_S_Int_vals m) k)', Smt::mapValue($m, $k)->smt);
        self::assertSame('(>= (select (Map_S_Int_pos m) k) 0)', Smt::mapHasKey($m, $k)->smt);
        self::assertTrue(Smt::mapKeyAt($m, Smt::int(0))->sort->isString());
        self::assertTrue(Smt::mapValue($m, $k)->sort->isInt());
        self::assertTrue(Smt::mapPosition($m, $k)->sort->isInt());
    }

    public function testATermOfAnotherSortIsNotAMap(): void
    {
        $this->expectException(LogicException::class);
        Smt::mapLength(Smt::symbol('l', Sort::list(Sort::int())));
    }

    public function testTwoMapsHaveNoStructuralPhpEquality(): void
    {
        $map = Sort::map(Sort::string(), Sort::int());
        $this->expectException(LogicException::class);
        Smt::phpEquals(Smt::symbol('a', $map), Smt::symbol('b', $map));
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Smt;

use LogicException;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\UnionMember;
use PhpstanContracts\Smt\UnionSort;
use PHPUnit\Framework\TestCase;

final class UnionSortTest extends TestCase
{
    public function testTheMembersAreInTheOrderOfTheKindsWhateverTheOrderTheyAreWrittenIn(): void
    {
        $written = UnionSort::of([
            new UnionMember(Sort::bool(), true),
            new UnionMember(Sort::string()),
            new UnionMember(Sort::bool(), false),
            new UnionMember(Sort::float()),
            new UnionMember(Sort::int()),
        ]);

        self::assertSame('int|float|string|false|true', $written->describe());
    }

    public function testTwoUnionsWithTheSameMembersAreTheSameSort(): void
    {
        $first = Sort::union(UnionSort::of([new UnionMember(Sort::float()), new UnionMember(Sort::string())]));
        $second = Sort::union(UnionSort::of([new UnionMember(Sort::string()), new UnionMember(Sort::float())]));

        self::assertTrue($first->equals($second));
        self::assertMatchesRegularExpression('/^U_[0-9a-f]{10}$/', $first->smt);
        self::assertSame('float|string', $first->describe());
    }

    public function testAnotherMemberOrTheLiteralFalseInsteadOfBoolIsAnotherSort(): void
    {
        $base = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool())]));

        self::assertFalse($base->equals(Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool(), false)]))));
        self::assertFalse($base->equals(Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float())]))));
    }

    public function testANullableUnionIsDescribedWithNullLast(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float())]));

        self::assertSame('int|float|null', Sort::nullable($union)->describe());
    }

    public function testAUnionContainsAFloatOnlyThroughAMemberWithAPayload(): void
    {
        self::assertTrue(Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float())]))->containsFloat());
        self::assertTrue(Sort::nullable(Sort::union(UnionSort::of([new UnionMember(Sort::float()), new UnionMember(Sort::string())])))->containsFloat());
        self::assertFalse(Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool(), false)]))->containsFloat());
    }

    public function testTermsUseThePositionalConstructorsAndTesters(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool(), false)]));
        $name = $union->smt;
        $five = Smt::unionValue($union, 0, Smt::int(5));
        $false = Smt::unionValue($union, 1);

        self::assertSame("({$name}_0 5)", $five->smt);
        self::assertSame("{$name}_1", $false->smt);
        self::assertSame("((_ is {$name}_0) x)", Smt::unionIs(Smt::symbol('x', $union), 0)->smt);
        self::assertSame("({$name}_0_v x)", Smt::unionPayload(Smt::symbol('x', $union), 0)->smt);
    }

    public function testALiteralMemberHasNoPayload(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool(), false)]));

        $this->expectException(LogicException::class);
        Smt::unionPayload(Smt::symbol('x', $union), 1);
    }
}

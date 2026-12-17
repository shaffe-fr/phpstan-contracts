<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use Closure;
use PhpstanContracts\Tests\Fixtures\PlatformFolds\FoldSep;
use PhpstanContracts\Tests\Fixtures\PlatformFolds\FoldTable;
use PhpstanContracts\Translate\EnumCaseValue;
use PhpstanContracts\Translate\PhpDocFold;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\ConstantTypeHelper;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * A PHPDoc type that reads a platform value is accepted on a platform when PHPStan's fold of the constant
 * contains the value PHP gives it there. The folds are PHPStan's own, of the initializers of FoldTable.
 */
final class PhpDocFoldTest extends PHPStanTestCase
{
    private function fold(): PhpDocFold
    {
        return new PhpDocFold(self::getContainer()->getByType(InitializerExprTypeResolver::class));
    }

    /**
     * The value PHP gives each constant on Linux, macOS and Windows.
     *
     * @return iterable<string, array{string, mixed}>
     */
    public static function platformValues(): iterable
    {
        $values = [
            'SEP' => ['/', '/', '\\'],
            'EOL' => ["\n", "\n", "\r\n"],
            'T' => [['Linux' => 1, 'x' => 2], ['Darwin' => 1, 'x' => 2], ['Windows' => 1, 'x' => 2]],
            // PHP keeps the position of the first key and the value of the last.
            'T2' => [['Linux' => 2], ['Darwin' => 1, 'Linux' => 2], ['Windows' => 1, 'Linux' => 2]],
            'T3' => [['Linux' => 1], ['Linux' => 2, 'Darwin' => 1], ['Linux' => 2, 'Windows' => 1]],
            'T4' => [['Linux' => 1, 'Linuxx' => 2], ['Darwin' => 1, 'Darwinx' => 2], ['Windows' => 1, 'Windowsx' => 2]],
            'MAX' => [20, 20, 10],
            'F' => [-0.0, -0.0, 1.0],
            'L' => [[2, 3], [2, 3], [1]],
            'SEP2' => [':', ':', '\\'],
        ];
        foreach ($values as $name => $perPlatform) {
            foreach (['linux', 'macos', 'windows'] as $index => $platform) {
                yield $name . ' on ' . $platform => [$name, $perPlatform[$index]];
            }
        }
        yield 'T5 on linux' => ['T5', ['/' => 2]];
        yield 'T5 on macos' => ['T5', ['/' => 2]];
    }

    #[DataProvider('platformValues')]
    public function testTheFoldContainsTheValueOfEachPlatform(string $name, mixed $value): void
    {
        $class = self::createReflectionProvider()->getClass(FoldTable::class);

        self::assertNull($this->fold()->containment($class, $name, $value));
    }

    public function testTheCaseOfAnEnumBackedByAPlatformConstantIsContainedOnEachPlatform(): void
    {
        $enum = self::createReflectionProvider()->getClass(FoldSep::class);

        self::assertNull($this->fold()->containment($enum, 'Dir', '/'));
        self::assertNull($this->fold()->containment($enum, 'Dir', '\\'));
        self::assertSame("'/'|'\\\\'", $this->fold()->containment($enum, 'Dir', ':'));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function wrongValues(): iterable
    {
        yield 'a separator of no system' => ['SEP', ':', "'/'|'\\\\'"];
        yield 'keys in another order' => ['T', ['x' => 2, 'Linux' => 1], "array{Windows?: 1, BSD?: 1, Darwin?: 1, Solaris?: 1, Linux?: 1, Unknown?: 1, x: 2}"];
        yield 'a required key missing' => ['T', ['Linux' => 1], "array{Windows?: 1, BSD?: 1, Darwin?: 1, Solaris?: 1, Linux?: 1, Unknown?: 1, x: 2}"];
        yield 'a float for an int' => ['MAX', 20.0, '10|20'];
        yield 'zero for minus zero' => ['F', 0.0, '-0.0|1.0'];
        yield 'a list of another length' => ['L', [2], 'array{1}|array{2, 3}'];
        // PHPStan orders the keys otherwise than PHP does on Windows.
        yield 'T5 on windows' => ['T5', ['\\' => 1, '/' => 2], "array{'/': 2, '\\'?: 1}"];
    }

    #[DataProvider('wrongValues')]
    public function testAValueTheFoldDoesNotContainIsRefusedWithTheFold(string $name, mixed $value, string $fold): void
    {
        $class = self::createReflectionProvider()->getClass(FoldTable::class);

        self::assertSame($fold, $this->fold()->containment($class, $name, $value));
    }

    public function testAGlobalPlatformConstantIsContainedOnlyForAValueOfSomeSystem(): void
    {
        self::assertNull($this->fold()->globalContainment('PHP_EOL', "\r\n"));
        self::assertSame("\"\\n\"|\"\\r\\n\"", $this->fold()->globalContainment('PHP_EOL', "\r"));
        // PHPStan types PHP_OS as non-falsy-string: no value is contained through a type that is not a constant.
        self::assertSame('non-falsy-string', $this->fold()->globalContainment('PHP_OS', 'Linux'));
    }

    /**
     * Types are built in the test, once PHPStan's container exists.
     *
     * @return iterable<string, array{Closure(): Type, mixed, bool}>
     */
    public static function folds(): iterable
    {
        $shape = static function (array $keys): Type {
            $builder = ConstantArrayTypeBuilder::createEmpty();
            foreach ($keys as [$key, $value, $optional]) {
                $builder->setOffsetValueType(ConstantTypeHelper::getTypeFromValue($key), new ConstantIntegerType($value), $optional);
            }

            return $builder->getArray();
        };
        $optionalLast = static fn (): Type => $shape([['a', 1, false], ['b', 2, true]]);
        $required = static fn (): Type => $shape([['a', 1, false], ['b', 2, false]]);
        // With one optional key, PHPStan makes a non-empty shape's key required; with two it keeps the accessory.
        $allOptional = static fn (): Type => $shape([['a', 1, true], ['b', 2, true]]);
        $optionalList = static fn (): Type => TypeCombinator::intersect($shape([[0, 1, true], [1, 2, true]]), new AccessoryArrayListType());
        $floats = static fn (): Type => TypeCombinator::union(ConstantTypeHelper::getTypeFromValue(1.0), ConstantTypeHelper::getTypeFromValue(2.0));

        yield 'string' => [static fn (): Type => new StringType(), 'x', false];
        yield 'non-falsy-string' => [static fn (): Type => new IntersectionType([new StringType(), new AccessoryNonFalsyStringType()]), 'x', false];
        yield 'an int in floats' => [$floats, 1, false];
        yield 'a float in floats' => [$floats, 1.0, true];
        yield 'an optional key left at the end' => [$optionalLast, ['a' => 1], true];
        yield 'every key' => [$optionalLast, ['a' => 1, 'b' => 2], true];
        yield 'a required key skipped' => [$required, ['b' => 2], false];
        yield 'a required key left at the end' => [$required, ['a' => 1], false];
        yield 'a key the shape does not have' => [$optionalLast, ['a' => 1, 'c' => 3], false];
        yield 'an element the shape does not hold' => [$optionalLast, ['a' => 2], false];
        yield 'an empty array in a shape of optional keys' => [$allOptional, [], true];
        yield 'an empty array in a non-empty shape' => [static fn (): Type => TypeCombinator::intersect($allOptional(), new NonEmptyArrayType()), [], false];
        yield 'a list in a list shape' => [$optionalList, [1], true];
        yield 'an array that is not a list in a list shape' => [$optionalList, [1 => 2], false];
        yield 'an array in a string' => [static fn (): Type => new StringType(), [], false];
        yield 'a case' => [static fn (): Type => new EnumCaseObjectType(FoldSep::class, 'Dir'), new EnumCaseValue(FoldSep::class, 'Dir'), true];
        yield 'a case of the enum type' => [static fn (): Type => new ObjectType(FoldSep::class), new EnumCaseValue(FoldSep::class, 'Dir'), true];
        yield 'a case of another class' => [static fn (): Type => new EnumCaseObjectType(FoldSep::class, 'Dir'), new EnumCaseValue(FoldTable::class, 'Dir'), false];
        yield 'a case in a string' => [static fn (): Type => new StringType(), new EnumCaseValue(FoldSep::class, 'Dir'), false];
    }

    /**
     * @param Closure(): Type $fold
     */
    #[DataProvider('folds')]
    public function testContainmentIsDecidedOnlyThroughConstantMembers(Closure $fold, mixed $value, bool $contained): void
    {
        $contains = new ReflectionMethod(PhpDocFold::class, 'contains');

        self::assertSame($contained, $contains->invoke(null, $fold(), $value));
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\DeclaredType;
use PhpstanContracts\Translate\EnumCaseValue;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\RefusalRule;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Class_;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP's coercion of a typed constant, property or parameter default: an int is widened to a float when
 * the type has float and no int, nothing else is converted.
 */
final class DeclaredTypeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function fits(): iterable
    {
        yield 'int in float' => ['float', 5, 5.0];
        yield 'int in ?float' => ['?float', 5, 5.0];
        yield 'int in float|string' => ['float|string', 5, 5.0];
        yield 'int in int|float' => ['int|float', 5, 5];
        yield 'int in mixed' => ['mixed', 5, 5];
        yield 'max int in float' => ['float', PHP_INT_MAX, 9.2233720368547758E+18];
        yield 'null in ?int' => ['?int', null, null];
        yield 'array in iterable' => ['iterable', [1], [1]];
        yield 'true in bool' => ['bool', true, true];
        yield 'false in false' => ['false', false, false];
        yield 'case in object' => ['object', new EnumCaseValue('E', 'A'), new EnumCaseValue('E', 'A')];
        yield 'case in UnitEnum' => ['\UnitEnum', new EnumCaseValue('E', 'A'), new EnumCaseValue('E', 'A')];
    }

    #[DataProvider('fits')]
    public function testAValueThatFitsIsStoredAsPhpStoresIt(string $type, mixed $value, mixed $stored): void
    {
        self::assertSame(PhpValues::canonical($stored), PhpValues::canonical(self::type($type)->fit($value, static fn (): bool => false, false, 'Constant K::C')));
    }

    /**
     * @return iterable<string, array{string, mixed, RefusalRule}>
     */
    public static function misfits(): iterable
    {
        yield 'int in string' => ['string', 5, RefusalRule::DeclaredType];
        yield 'float in int' => ['int', 5.0, RefusalRule::DeclaredType];
        yield 'int in bool' => ['bool', 1, RefusalRule::DeclaredType];
        yield 'float in int|string' => ['int|string', 1.5, RefusalRule::DeclaredType];
        yield 'null in int' => ['int', null, RefusalRule::DeclaredType];
        yield 'true in false' => ['false', true, RefusalRule::DeclaredType];
        yield 'case in int' => ['int', new EnumCaseValue('E', 'A'), RefusalRule::DeclaredTypeCase];
    }

    #[DataProvider('misfits')]
    public function testAValueThatDoesNotFitIsRefused(string $type, mixed $value, RefusalRule $rule): void
    {
        try {
            self::type($type)->fit($value, static fn (): bool => false, false, 'Constant K::C');
            self::fail('The value does not fit.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame($rule, $refusal->rule, $refusal->getMessage());
        }
    }

    public function testACaseOfAClassThatCannotBeFoundIsRefusedConservatively(): void
    {
        try {
            self::type('Missing')->fit(new EnumCaseValue('E', 'A'), static fn (): ?bool => null, false, 'Constant K::C');
            self::fail('The class cannot be found.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame(RefusalRule::DeclaredTypeUnresolved, $refusal->rule);
        }
    }

    public function testTheLiteralNullOfAParameterMakesItsTypeNullable(): void
    {
        self::assertNull(self::type('int')->fit(null, static fn (): bool => false, true, 'Parameter $x', true));
    }

    private static function type(string $type): DeclaredType
    {
        $class = ((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php class K { const ' . $type . ' C = 1; }') ?? [])[0] ?? null;
        self::assertInstanceOf(Class_::class, $class);
        $constant = $class->stmts[0];
        self::assertInstanceOf(ClassConst::class, $constant);
        self::assertNotNull($constant->type);

        return DeclaredType::fromNode($constant->type, 'K', null);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Tests\Fixtures\ConstantTablesFolding;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Type;

require_once __DIR__ . '/../../Fixtures/ConstantTablesFolding.php';

/**
 * A table is read from the array PHPStan folds a constant to, so that array must be the array PHP builds:
 * the same keys, in the same order, with the same values. This compares the two for the initializers that
 * are accepted, and shows that the ones that are refused are the ones where they differ.
 */
final class ConstantTableFoldingTest extends PHPStanTestCase
{
    /**
     * @return list<array{string}>
     */
    public static function accepted(): array
    {
        return [['SPREAD'], ['DUPLICATE'], ['NUMERIC_KEYS'], ['ALL_KEYED'], ['STRING_SPREAD'], ['OF_NOT_WIDENED']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('accepted')]
    public function testFoldedTableIsThePhpArray(string $name): void
    {
        [$keys, $values] = $this->folded($name);
        $php = constant(ConstantTablesFolding::class . '::' . $name);
        $this->assertIsArray($php);

        $this->assertSame(array_keys($php), $keys, $name . ': keys and their order');
        $this->assertSame(array_values($php), $values, $name . ': values');
    }

    /**
     * @return list<array{string}>
     */
    public static function refused(): array
    {
        // NULL_KEY (a deprecation under PHP 8.5) and OVERFLOW (an Error) cannot be evaluated here.
        return [['NEGATIVE_THEN_AUTO'], ['PLUS'], ['NEGATIVE_THEN_SPREAD'], ['NEGATIVE_THEN_SPREAD_CONSTANT'], ['NEGATIVE_THEN_NESTED_SPREAD']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testFoldedTableOfARefusedInitializerIsNotThePhpArray(string $name): void
    {
        [$keys] = $this->folded($name);
        $php = constant(ConstantTablesFolding::class . '::' . $name);
        $this->assertIsArray($php);

        $this->assertNotSame(array_keys($php), $keys, $name);
    }

    /**
     * A constant declared float that holds an int is refused inside another initializer.
     */
    public function testFoldedInitializerReadingAFloatConstantHoldingAnIntIsNotThePhpValue(): void
    {
        foreach (['OF_WIDENED', 'OF_WIDENED_UNION'] as $name) {
            [, $values] = $this->folded($name);
            $php = self::evaluated($name);
            $this->assertIsArray($php);
            $this->assertSame([5], $values, $name . ': folded');
            $this->assertSame([5.0], array_values($php), $name . ': PHP');
        }

        $this->assertSame([true], $this->foldedType('WIDENED_IS_INT')->getConstantScalarValues());
        $this->assertFalse(self::evaluated('WIDENED_IS_INT'));
    }

    /**
     * Through reflection, so that PHPStan, which analyses this test, does not fold it.
     */
    private static function evaluated(string $name): mixed
    {
        return (new \ReflectionClassConstant(ConstantTablesFolding::class, $name))->getValue();
    }

    private function foldedType(string $name): Type
    {
        $class = self::getContainer()->getByType(ReflectionProvider::class)->getClass(ConstantTablesFolding::class);

        return self::getContainer()->getByType(InitializerExprTypeResolver::class)->getType(
            $class->getConstant($name)->getValueExpr(),
            InitializerExprContext::fromClassReflection($class),
        );
    }

    /**
     * @return array{list<int|string>, list<mixed>}
     */
    private function folded(string $name): array
    {
        $arrays = $this->foldedType($name)->getConstantArrays();
        $this->assertCount(1, $arrays);
        $this->assertInstanceOf(ConstantArrayType::class, $arrays[0]);
        $this->assertSame([], $arrays[0]->getOptionalKeys());

        $keys = [];
        foreach ($arrays[0]->getKeyTypes() as $key) {
            $keys[] = $key instanceof ConstantIntegerType ? $key->getValue() : (string) $key->getValue();
        }
        $values = [];
        foreach ($arrays[0]->getValueTypes() as $value) {
            $values[] = $value->getConstantScalarValues()[0];
        }

        return [$keys, $values];
    }
}

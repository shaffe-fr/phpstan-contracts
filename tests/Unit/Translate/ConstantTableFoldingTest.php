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
        return [['SPREAD'], ['DUPLICATE'], ['NUMERIC_KEYS'], ['ALL_KEYED'], ['STRING_SPREAD']];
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
     * @return array{list<int|string>, list<mixed>}
     */
    private function folded(string $name): array
    {
        $class = self::getContainer()->getByType(ReflectionProvider::class)->getClass(ConstantTablesFolding::class);
        $constant = $class->getConstant($name);
        $type = self::getContainer()->getByType(InitializerExprTypeResolver::class)->getType(
            $constant->getValueExpr(),
            InitializerExprContext::fromClassReflection($class),
        );
        $arrays = $type->getConstantArrays();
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

<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures;
use PhpstanContracts\Attribute\Ensures;
/**
 * Constants and enums whose initializer PHP rejects at run time while PHPStan folds a value for it.
 * The classes they read are declared last in this file, so that PHP does not evaluate them while compiling it.
 */
final class ConstantTablesTypes
{
    public const array TABLE_TYPED = ['a' => ConstantTablesTypesTyped::TYPED];
    #[Ensures('$result === "x"')]
    public static function nestedMissingKey(): ConstantTablesTypesNestedMissing
    {
        return ConstantTablesTypesNestedMissing::A;
    }
    #[Ensures('$result === ConstantTablesTypesNestedMod::A')]
    public static function nestedModuloByZero(): ConstantTablesTypesNestedMod
    {
        return ConstantTablesTypesNestedMod::A;
    }
    #[Ensures('$result === "x"')]
    public static function typedTableElement(): string
    {
        return self::TABLE_TYPED['a'];
    }
    #[Ensures('$result === "x"')]
    public static function typedDirect(): string
    {
        return ConstantTablesTypesTyped::TYPED;
    }
    #[Ensures('$result === ConstantTablesTypesTypedMismatch::A')]
    public static function typedConstantOfEnum(): ConstantTablesTypesTypedMismatch
    {
        return ConstantTablesTypesTypedMismatch::A;
    }
    #[Ensures('$result === 5.0')]
    public static function intWidenedToFloat(): float
    {
        return ConstantTablesTypesTyped::WIDENED;
    }
    #[Ensures('$result === ConstantTablesTypesCaseWrongType::A')]
    public static function caseWrongType(): ConstantTablesTypesCaseWrongType
    {
        return ConstantTablesTypesCaseWrongType::A;
    }
    #[Ensures('$result === ConstantTablesTypesDuplicate::A')]
    public static function caseDuplicate(): ConstantTablesTypesDuplicate
    {
        return ConstantTablesTypesDuplicate::A;
    }
}
final class ConstantTablesTypesTyped
{
    public const int TYPED = ConstantTablesTypesValues::STR;
    public const float WIDENED = ConstantTablesTypesValues::INT;
}
enum ConstantTablesTypesNestedMissing: string
{
    case A = 'a';
    const array C = ['k' => ConstantTablesTypesValues::MAP['nope']];
}
enum ConstantTablesTypesNestedMod: int
{
    case A = 1;
    const array C = [1 % ConstantTablesTypesValues::ZERO];
}
enum ConstantTablesTypesTypedMismatch: string
{
    case A = 'a';
    const int C = ConstantTablesTypesValues::STR;
}
enum ConstantTablesTypesCaseWrongType: string
{
    case A = 'a';
    case B = ConstantTablesTypesValues::INT;
}
enum ConstantTablesTypesDuplicate: string
{
    case A = 'a';
    case B = ConstantTablesTypesValues::A_STR;
}
final class ConstantTablesTypesValues
{
    public const array MAP = ['x' => 'y'];
    public const int ZERO = 0;
    public const string STR = 'str';
    public const int INT = 5;
    public const string A_STR = 'a';
}

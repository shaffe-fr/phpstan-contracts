<?php
declare(strict_types=1);
namespace PhpstanContracts\Tests\Fixtures;
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;

/**
 * Initializers whose folded array is not the array PHP builds.
 */
final class ConstantTablesFolding
{
    public const array NEGATIVE_THEN_AUTO = [-5 => 'a', 'b'];
    public const array NEGATIVE_BY_NAME = ['x' => self::NEGATIVE_THEN_AUTO];
    public const array PLUS = [-5 => 'a'] + [0 => 'x', 1 => 'y'];
    public const array OVERFLOW = [...[PHP_INT_MAX => 'a'], ...['b']];
    public const array NULL_KEY = [null => 'a'];
    public const array SPREAD = [...[3 => 'a', 1 => 'b'], 'c'];
    public const array DUPLICATE = [1 => 'a', 1 => 'b'];
    public const array NUMERIC_KEYS = ['1' => 'a', '01' => 'b', true => 'c'];
    public const array NEGATIVE_THEN_SPREAD = [-5 => 'a', ...['b']];
    public const array LIST = ['b'];
    public const array NEGATIVE_THEN_SPREAD_CONSTANT = [-5 => 'a', ...self::LIST];
    public const array NEGATIVE_THEN_NESTED_SPREAD = [-5 => 'a', ...[...['b']]];
    public const array STRING_SPREAD = ['k' => 1, ...['m' => 2]];
    public const string PICK = [-5 => 'a', 'b'][0];
    public const array OF_NEGATIVE = [...self::NEGATIVE_THEN_AUTO];
    public const string OS = PHP_OS;
    public const string OF_ENUM = ConstantTablesFoldingEnum::A->value;
    public const array MAX_THEN_SPREAD = [PHP_INT_MAX => 'a', ...['b']];
    public const array INTS = [-5 => 1, 2];
    #[\Deprecated]
    public const string OLD = 'old';
    public const array ALL_KEYED = [-5 => 'a', 0 => 'b'];
    public const array OF_CASE = ['b' => ConstantTablesFoldingEnumB::B];
    public const array MAP = ['x' => 'y'];
    public const int ZERO = 0;
    public const int FIVE = 5;
    public const float WIDENED = self::FIVE;
    public const float|string WIDENED_UNION = 5;
    public const int|float NOT_WIDENED = self::FIVE;
    public const array OF_WIDENED = ['a' => self::WIDENED];
    public const array OF_WIDENED_UNION = ['a' => self::WIDENED_UNION];
    public const array OF_NOT_WIDENED = ['a' => self::NOT_WIDENED];
    public const bool WIDENED_IS_INT = self::WIDENED === 5;

    #[Ensures('$result === "b"')]
    public static function negativeThenAutomatic(): string
    {
        return self::NEGATIVE_THEN_AUTO[0];
    }

    #[Ensures('$result === 2')]
    public static function negativeThenAutomaticCount(): int
    {
        return count(self::OF_NEGATIVE);
    }

    #[Ensures('$result === "b"')]
    public static function negativeThenSpread(): string
    {
        return self::NEGATIVE_THEN_SPREAD[0];
    }

    #[Ensures('$result === "b"')]
    public static function negativeThenSpreadConstant(): string
    {
        return self::NEGATIVE_THEN_SPREAD_CONSTANT[0];
    }

    #[Ensures('$result === 2')]
    public static function negativeThenNestedSpread(): int
    {
        return count(self::NEGATIVE_THEN_NESTED_SPREAD);
    }

    #[Ensures('$result === 2')]
    public static function stringSpread(): int
    {
        return self::STRING_SPREAD['m'];
    }

    #[Ensures('$result === "b"')]
    public static function misfoldedPick(): string
    {
        return self::PICK;
    }

    #[Pure]
    public static function plusOnTables(): bool
    {
        return isset(self::PLUS[0]);
    }

    #[Ensures('$result === 3')]
    public static function overflowingKey(): int
    {
        return count(self::OVERFLOW);
    }

    #[Ensures('$result === "a"')]
    public static function nullKey(): string
    {
        return self::NULL_KEY[''];
    }

    #[Ensures('$result === "b"')]
    public static function allKeyed(): string
    {
        return self::ALL_KEYED[0];
    }

    #[Ensures('$result === true')]
    public static function searchesAnOverflowingTable(): bool
    {
        return in_array('a', self::OVERFLOW, true);
    }

    #[Ensures('$result === "x"')]
    public static function notATable(): string
    {
        return self::OS;
    }

    /**
     * @return array<string, float>
     */
    #[Ensures('$result[\'oz\'] === 28.0 && $result[\'kg\'] === 1000.0')]
    public static function writesToACopyOfATable(): array
    {
        $table = ConstantTables::FACTORS;
        $table['oz'] = 28.0;
        return $table;
    }
    #[Ensures('$result === "b"')]
    public static function enumValue(): string
    {
        return ConstantTablesFoldingEnum::A->value;
    }
    #[Ensures('$result === "b"')]
    public static function enumValueOfConstant(): string
    {
        return self::OF_ENUM;
    }
    #[Ensures('$result === "a"')]
    public static function maxThenSpread(): string
    {
        return self::MAX_THEN_SPREAD[PHP_INT_MAX];
    }
    #[Ensures('$result === "k"')]
    public static function plainConstantOfEnum(): string
    {
        return ConstantTablesFoldingReadConst::K;
    }
    #[Ensures('$result === ConstantTablesFoldingConstSibling::A')]
    public static function caseWithMisfoldedConstant(): ConstantTablesFoldingConstSibling
    {
        return ConstantTablesFoldingConstSibling::A;
    }
    #[Ensures('$result === ConstantTablesFoldingConstSibling::A')]
    public static function fromWithMisfoldedConstant(): ConstantTablesFoldingConstSibling
    {
        return ConstantTablesFoldingConstSibling::from('a');
    }
    #[Ensures('$result === ConstantTablesFoldingConstSibling::A')]
    public static function tryFromWithMisfoldedConstant(): ?ConstantTablesFoldingConstSibling
    {
        return ConstantTablesFoldingConstSibling::tryFrom('a');
    }
    #[Ensures('$result === ConstantTablesFoldingDeprecatedConst::A')]
    public static function deprecatedConstantOfEnum(): ConstantTablesFoldingDeprecatedConst
    {
        return ConstantTablesFoldingDeprecatedConst::A;
    }
    #[Ensures('$result === ConstantTablesFoldingInterfaceSibling::A')]
    public static function deprecatedConstantOfInterface(): ConstantTablesFoldingInterfaceSibling
    {
        return ConstantTablesFoldingInterfaceSibling::A;
    }
    #[Ensures('$result instanceof ConstantTablesFoldingEnumB')]
    public static function enumCaseInTable(): ConstantTablesFoldingEnumB
    {
        return self::OF_CASE['b'];
    }
    #[Ensures('$result === ConstantTablesFoldingEnum::B')]
    public static function siblingCase(): ConstantTablesFoldingEnum
    {
        return ConstantTablesFoldingEnum::B;
    }
    #[Ensures('$result === ConstantTablesFoldingInts::B')]
    public static function siblingIntCase(): ConstantTablesFoldingInts
    {
        return ConstantTablesFoldingInts::B;
    }
    #[Ensures('$result === ConstantTablesFoldingDeprecated::B')]
    public static function siblingDeprecated(): ConstantTablesFoldingDeprecated
    {
        return ConstantTablesFoldingDeprecated::B;
    }
    #[Ensures('$result === "k"')]
    public static function enumWithoutCases(): string
    {
        return ConstantTablesFoldingNoCase::K;
    }
    #[Ensures('$result === ConstantTablesFoldingMissingKey::A')]
    public static function siblingMissingKey(): ConstantTablesFoldingMissingKey
    {
        return ConstantTablesFoldingMissingKey::A;
    }
    #[Ensures('$result === ConstantTablesFoldingModZero::A')]
    public static function siblingModuloByZero(): ConstantTablesFoldingModZero
    {
        return ConstantTablesFoldingModZero::A;
    }
    #[Ensures('$result === ConstantTablesFoldingCaseMissing::A')]
    public static function siblingCaseMissingKey(): ConstantTablesFoldingCaseMissing
    {
        return ConstantTablesFoldingCaseMissing::A;
    }
    #[Ensures('$result === ConstantTablesFoldingWithTrait::A')]
    public static function traitConstantOfEnum(): ConstantTablesFoldingWithTrait
    {
        return ConstantTablesFoldingWithTrait::A;
    }
    #[Ensures('$result === ConstantTablesFoldingPrivConst::A')]
    public static function privateConstantOfEnum(): ConstantTablesFoldingPrivConst
    {
        return ConstantTablesFoldingPrivConst::A;
    }
    // PHP gives 5.0, so a proof of === 5 would be false.
    #[Ensures('$result === 5')]
    public static function widenedInTable(): int|float
    {
        return self::OF_WIDENED['a'];
    }
    #[Ensures('$result === 5')]
    public static function widenedUnionInTable(): int|float|string
    {
        return self::OF_WIDENED_UNION['a'];
    }
    // PHP gives false.
    #[Ensures('$result === true')]
    public static function widenedComparedInAnInitializer(): bool
    {
        return self::WIDENED_IS_INT;
    }
    #[Ensures('$result === 5.0')]
    public static function widenedReadDirectly(): float
    {
        return self::WIDENED;
    }
    #[Ensures('$result === 5')]
    public static function notWidenedInTable(): int|float
    {
        return self::OF_NOT_WIDENED['a'];
    }
    // PHP throws a TypeError: the value of case B is 5.0.
    #[Ensures('$result === ConstantTablesFoldingWidenedCase::A')]
    public static function widenedCaseValue(): ConstantTablesFoldingWidenedCase
    {
        return ConstantTablesFoldingWidenedCase::A;
    }
}
enum ConstantTablesFoldingWidenedCase: int
{
    case A = 1;
    case B = ConstantTablesFolding::WIDENED;
}
enum ConstantTablesFoldingEnum: string
{
    case A = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
    case B = 'x';
}
enum ConstantTablesFoldingInts: int
{
    case A = ConstantTablesFolding::INTS[0];
    case B = 9;
}
enum ConstantTablesFoldingDeprecated: string
{
    case A = ConstantTablesFolding::OLD;
    case B = 'x';
}
enum ConstantTablesFoldingEnumB: string
{
    case A = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
    case B = 'x';
}
enum ConstantTablesFoldingReadConst: string
{
    case A = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
    case B = 'x';
    const string K = 'k';
}
enum ConstantTablesFoldingConstSibling: string
{
    case A = 'a';
    const ?string C = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
}
enum ConstantTablesFoldingDeprecatedConst: string
{
    case A = 'a';
    const D = ConstantTablesFolding::OLD;
}
interface ConstantTablesFoldingOldInterface
{
    const FROM_IFACE = ConstantTablesFolding::OLD;
}
enum ConstantTablesFoldingInterfaceSibling: string implements ConstantTablesFoldingOldInterface
{
    case A = 'a';
}
enum ConstantTablesFoldingNoCase: string
{
    const string K = 'k';
    const ?string C = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
}
enum ConstantTablesFoldingMissingKey: string
{
    case A = 'a';
    const ?string C = ConstantTablesFolding::MAP['nope'];
}
enum ConstantTablesFoldingModZero: int
{
    case A = 1;
    const int C = 1 % ConstantTablesFolding::ZERO;
}
enum ConstantTablesFoldingCaseMissing: string
{
    case A = 'a';
    case B = ConstantTablesFolding::MAP['nope'];
}
trait ConstantTablesFoldingTrait
{
    const ?string TC = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
}
enum ConstantTablesFoldingWithTrait: string
{
    use ConstantTablesFoldingTrait;
    case A = 'a';
}
enum ConstantTablesFoldingPrivConst: string
{
    case A = 'a';
    private const ?string C = ConstantTablesFolding::NEGATIVE_THEN_AUTO[0];
}

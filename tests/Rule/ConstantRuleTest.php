<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\AnnotatedFinal;
use PhpstanContracts\Tests\Fixtures\ConstantFixture;
use PhpstanContracts\Tests\Fixtures\ConstantInitializers;
use PhpstanContracts\Tests\Fixtures\ConstantOutsider;
use PhpstanContracts\Tests\Fixtures\ConstantTables;
use PhpstanContracts\Tests\Fixtures\ConstantTablesFolding;
use PhpstanContracts\Tests\Fixtures\ConstantTablesTypes;
use PhpstanContracts\Tests\Fixtures\GlobalConstantInitializers;
use PhpstanContracts\Tests\Fixtures\LateBinding;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

final class ConstantRuleTest extends RuleFixtureTestCase
{
    /**
     * A bootstrap file of PHPStan defines a constant that only exists at runtime.
     *
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [...parent::getAdditionalConfigFiles(), __DIR__ . '/../config/runtime-constants.neon'];
    }

    public function testClassConstants(): void
    {
        $this->assertOutcomes([
            ConstantFixture::class => [
                'tryFrom' => [],
                'constantsInContracts' => [],
                'foldedConstantExpression' => [],
                'floatConstant' => [],
                'floatConstantWrittenAsAnInt' => [],
                'stringConstant' => [],
                'boolConstant' => [],
                'constantHoldingAnEnumCase' => [],
                'staticOnAFinalClass' => [],
                'inheritedConstant' => [],
                'constantOfAnotherClass' => [],
                'ownPrivateConstant' => [],
                'ownProtectedConstant' => [],
                'nullableFloatConstantWrittenAsAnInt' => [],
                'unionFloatConstantWrittenAsAnInt' => [],

                'tryFromBroken' => ['contracts.ensuresViolated: Counterexample: $webId = 1000000 => $result = 99000000'],

                'listConstant' => [],
                'parentConstant' => ['contracts.unsupported: parent:: is not supported'],
                'classNameConstant' => ['contracts.unsupported: (::class)'],
                'privateConstantOfAnotherClass' => ['contracts.unsupported: ConstantBase::HIDDEN is not accessible here'],
                'missingConstant' => ['contracts.unsupported: has no constant MISSING'],
            ],
        ]);
    }

    public function testLateStaticBinding(): void
    {
        $this->assertOutcomes([
            LateBinding::class => [
                'selfIsStaticallyBound' => [],
                'finalConstantThroughStatic' => [],
                'classNameIsStaticallyBound' => [],

                'overridableConstantThroughStatic' => ['contracts.unsupported: static::LIMIT is late bound: a subclass of PhpstanContracts\Tests\Fixtures\LateBinding can override the constant'],
                'lateBindingInAContract' => ['contracts.unsupported: static::LIMIT is late bound'],
                'lateBoundCall' => ['contracts.unsupported: PhpstanContracts\Tests\Fixtures\LateBinding::from() can be overridden: PhpstanContracts\Tests\Fixtures\LateBinding is not final'],
                'from' => [],
            ],
            AnnotatedFinal::class => [
                'limit' => ['contracts.unsupported: static::LIMIT is late bound'],
            ],
            ConstantOutsider::class => [
                'protectedConstantOfAnotherClass' => ['contracts.unsupported: ConstantBase::GUARDED is not accessible here'],
            ],
        ]);
    }

    /**
     * A folded value is wrong when reading the constant triggers a deprecation or converts a
     * float to an int implicitly, or when its initializer turns a float into a string, which
     * depends on the precision setting.
     */
    public function testConstantsWhoseFoldedValueCannotBeTrusted(): void
    {
        $this->assertOutcomes([
            ConstantInitializers::class => [
                'readsADeprecatedConstant' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\DeprecatedLimits::LIMIT is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'readsAConstantBuiltFromADeprecatedOne' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\DeprecatedLimits::LIMIT is deprecated'],
                'readsAConstant' => [],
                'readsADeprecatedCase' => ['contracts.unsupported: Enum case PhpstanContracts\Tests\Fixtures\Mode::Legacy is deprecated'],
                'matchesADeprecatedCase' => ['contracts.unsupported: Enum case PhpstanContracts\Tests\Fixtures\Mode::Legacy is deprecated'],
                'readsACase' => [],
                'concatenatesAFloatInAConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'concatenatesADivisionInAConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to a string'],
                'searchesAListWithAFloatLabel' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to a string'],
                'concatenatesAnIntInAConstant' => [],
                'ordersAFloatAndAStringInAConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'comparesAFloatAndAStringWithTheSpaceshipInAConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to a string'],
                'ordersAFloatAndAnIntInAConstant' => [],
                'comparesAFloatAndAStringForEqualityInAConstant' => [],
                'masksAFloatInAConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to an int implicitly, which runs the error handler unless the float holds an integer in the range of int.'],
                'indexesWithAFloatInAConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\Tests\Fixtures\ConstantInitializers converts a float to an int implicitly'],
                'masksAnIntInAConstant' => [],
                'readsTheValueOfAnEnumWithAFloatLabel' => ['contracts.unsupported: ->value of FloatLabel is not supported: An initializer in PhpstanContracts\Tests\Fixtures\FloatLabel converts a float to a string'],
            ],
            GlobalConstantInitializers::class => [
                'readsAGlobalConstantThatPrintsAFloat' => ['contracts.unsupported: The initializer of constant PhpstanContracts\Tests\Fixtures\PRINTED converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'concatenatesAGlobalConstantThatPrintsAFloat' => ['contracts.unsupported: The initializer of constant PhpstanContracts\Tests\Fixtures\PRINTED converts a float to a string'],
                'readsABoolThatComparesAPrintedFloat' => ['contracts.unsupported: The initializer of constant PhpstanContracts\Tests\Fixtures\PRINTS_SHORT converts a float to a string'],
                'readsABoolThatOrdersAFloatAndAString' => ['contracts.unsupported: The initializer of constant PhpstanContracts\Tests\Fixtures\ORDERS_A_PRINTED_FLOAT converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'readsAGlobalConstantThatMasksAFloat' => [],
                'readsAConstantDefinedByDefine' => ['contracts.unsupported: The initializer of constant PRINTED_BY_DEFINE converts a float to a string'],
                'readsTheValueOfAnEnumCaseSetByAGlobalConstant' => ['contracts.unsupported: ->value of GlobalLabel is not supported: The initializer of constant PhpstanContracts\Tests\Fixtures\PRINTED converts a float to a string'],
                'readsAGlobalIntConstant' => [],
                'readsAGlobalConstantThatPrintsAnInt' => [],
                'readsAConstantOnlyKnownAtRuntime' => ['contracts.unsupported: The initializer of constant PhpstanContracts\Tests\Fixtures\DEFINED_AT_RUNTIME cannot be checked for a float converted to a string: no file defines it.'],
                'typesAParameterWithAConstantOnlyKnownAtRuntime' => ['contracts.unsupported: reads the constant PhpstanContracts\Tests\Fixtures\DEFINED_AT_RUNTIME, whose definition cannot be followed (no file defines it), so the proof would not be redone when it changes.'],
            ],
        ]);
    }
    public function testTables(): void
    {
        $this->assertOutcomes([
            ConstantTables::class => [
                'factorOfAKnownUnit' => [],
                'factorOfAnUnknownUnit' => ['contracts.undefinedKey: `self::FACTORS[$unit]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `array_key_exists($unit, self::FACTORS)` or `isset(self::FACTORS[$unit])`, or state the range with #[Requires]. Counterexample: $unit = \'oz\'.'],
                'factorOfAnyString' => ['contracts.undefinedKey: `self::FACTORS[$unit]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `array_key_exists($unit, self::FACTORS)` or `isset(self::FACTORS[$unit])`, or state the range with #[Requires]. Counterexample: $unit = \'k\'.'],
                'factorOfALiteralKey' => [],
                'factorOfAMissingLiteralKey' => ['contracts.unsupported: array{kg: float, g: float, lb: float} has no key \'oz\'; its keys are \'g\', \'kg\' and \'lb\'.'],
                'factorWithADefault' => [],
                'factorWithADefaultBroken' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result >= 2.0\')] can be violated. Counterexample: $unit = \'k\' => $result = 1.0 (return at line 120).'],
                'factorAfterIsset' => [],
                'factorAfterArrayKeyExists' => [],
                'countsTheTable' => [],
                'countsTheTableBroken' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 3\')] can be violated. Counterexample: no parameters => $result = 4 (return at line 152).'],
                'knowsTheUnits' => [],
                'searchesTheValues' => [],
                'returnsTheTableAsAMap' => [],
                'daysOfAMonth' => [],
                'daysOfAMonthOutsideTheTable' => ['contracts.undefinedKey: `self::DAYS[$month]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `array_key_exists($month, self::DAYS)` or `isset(self::DAYS[$month])`, or state the range with #[Requires]. Counterexample: $month = 4.'],
                'codeAt' => [],
                'codeAtOutsideTheList' => ['contracts.undefinedKey: `self::CODES[$index]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `$index >= 0 && $index < count(self::CODES)` or `isset(self::CODES[$index])`, or state the range with #[Requires]. Counterexample: $index = 3.'],
                'countsTheEmptyTable' => [],
                'readsANullableValue' => [],
                'readsANullValue' => [],
                'readsABoolTable' => [],
                'readsAnEnumCase' => [],
                'readsAValueOfACurrentConstant' => [],
                'readsAKeyBuiltFromAnEnumValue' => [],
                'readsAnArrayWithMixedKeys' => ['contracts.unsupported: An array literal with both int and string keys is not supported: declare array<string, V> or array<int, V>, and use keys of one type.'],
                'readsANestedArray' => ['contracts.unsupported: An element of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::NESTED is an array: only a table of ints, floats, strings, bools, null or enum cases is supported, not a table of arrays.'],
                'readsADeprecatedValue' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\DeprecatedTableMembers::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'readsADeprecatedCaseValue' => ['contracts.unsupported: Enum case PhpstanContracts\\Tests\\Fixtures\\TableMode::Legacy is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'readsAValueThatPrintsAFloat' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTables converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'readsAFloatKey' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTables converts a float to an int implicitly, which runs the error handler unless the float holds an integer in the range of int.'],
                'readsAWholeFloatKey' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTables converts a float to an int implicitly, which runs the error handler unless the float holds an integer in the range of int.'],
                'readsAGlobalConstantThatPrintsAFloat' => ['contracts.unsupported: The initializer of constant PhpstanContracts\\Tests\\Fixtures\\PRINTED converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'readsAGlobalConstant' => [],
                'readsAConstantOnlyKnownAtRuntime' => ['contracts.unsupported: The initializer of constant PhpstanContracts\\Tests\\Fixtures\\DEFINED_AT_RUNTIME cannot be checked for a float converted to a string: no file defines it.'],
                'readsAnotherClassPrivateTable' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\DeprecatedTableMembers::HIDDEN is not accessible here.'],
                'readsAnOwnTable' => [],
            ],
        ]);
    }

    public function testTableFolding(): void
    {
        $this->assertOutcomes([
            ConstantTablesFolding::class => [
                'negativeThenAutomatic' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'negativeThenAutomaticCount' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'negativeThenSpread' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and a spread of int keys, which numbers them like items without a key, and PHPStan does not number them as PHP does after a negative key or a key near PHP_INT_MAX. Write every key instead of the spread.'],
                'negativeThenSpreadConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and a spread of int keys, which numbers them like items without a key, and PHPStan does not number them as PHP does after a negative key or a key near PHP_INT_MAX. Write every key instead of the spread.'],
                'negativeThenNestedSpread' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and a spread of int keys, which numbers them like items without a key, and PHPStan does not number them as PHP does after a negative key or a key near PHP_INT_MAX. Write every key instead of the spread.'],
                'misfoldedPick' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'stringSpread' => [],
                'plusOnTables' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding joins arrays with +, which PHPStan folds with the keys in another order than PHP. Write the table in full, or join string-keyed tables with [...self::A, ...self::B], which does not behave like + when a key is in both.'],
                'overflowingKey' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OVERFLOW does not fold to an array with a known set of keys: PHPStan folds int keys near PHP_INT_MAX in a spread to optional keys. Write the keys out.'],
                'nullKey' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding uses null as an array key, which PHP 8.5 reports as deprecated, running the error handler. Write the key as \'\'.'],
                'allKeyed' => [],
                'searchesAnOverflowingTable' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OVERFLOW does not fold to an array with a known set of keys: PHPStan folds int keys near PHP_INT_MAX in a spread to optional keys. Write the keys out.'],
                'notATable' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OS has type string; only constants holding a single int, float, string, bool or enum case are supported.'],
                'writesToACopyOfATable' => [],
                'enumValue' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'enumValueOfConstant' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'maxThenSpread' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and a spread of int keys, which numbers them like items without a key, and PHPStan does not number them as PHP does after a negative key or a key near PHP_INT_MAX. Write every key instead of the spread.'],
                'siblingCase' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnum evaluates all its cases and constants when one is read, and its case A is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'siblingIntCase' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingInts evaluates all its cases and constants when one is read, and its case A is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'plainConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingReadConst evaluates all its cases and constants when one is read, and its case A is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'caseWithMisfoldedConstant' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling evaluates all its cases and constants when one is read, and its constant C is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'fromWithMisfoldedConstant' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling evaluates all its cases and constants when one is read, and its constant C is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'tryFromWithMisfoldedConstant' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling evaluates all its cases and constants when one is read, and its constant C is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'deprecatedConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingDeprecatedConst evaluates all its cases and constants when one is read, and its constant D is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'deprecatedConstantOfInterface' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingInterfaceSibling evaluates all its cases and constants when one is read, and its constant FROM_IFACE is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'enumCaseInTable' => [],
                'siblingDeprecated' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingDeprecated evaluates all its cases and constants when one is read, and its case A is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'enumWithoutCases' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingNoCase evaluates all its cases and constants when one is read, and its constant C is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'siblingMissingKey' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingMissingKey evaluates all its cases and constants when one is read, and its constant C is refused: PHPStan cannot compute its initializer (it folds to mixed), and PHP fails or runs the error handler when it evaluates it. Fix the initializer, or move the constant out of the enum.'],
                'siblingModuloByZero' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingModZero evaluates all its cases and constants when one is read, and its constant C is refused: PHPStan cannot compute its initializer (it folds to mixed), and PHP fails or runs the error handler when it evaluates it. Fix the initializer, or move the constant out of the enum.'],
                'siblingCaseMissingKey' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingCaseMissing evaluates all its cases and constants when one is read, and its case B is refused: PHPStan cannot compute its initializer (it folds to mixed), and PHP fails or runs the error handler when it evaluates it. Fix the initializer, or move the constant out of the enum.'],
                'traitConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingWithTrait evaluates all its cases and constants when one is read, and its constant TC is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'privateConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingPrivConst evaluates all its cases and constants when one is read, and its constant C is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding mixes items with a key and items without one: PHP 8.3 numbers an automatic key after an explicit one differently from PHPStan when that key is negative or near PHP_INT_MAX. Write every key, or none.'],
                'widenedInTable' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding reads PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::WIDENED, which is declared float and written as the int 5: PHP turns it into a float, but PHPStan reads it there as the int. Write the value of WIDENED as a float.'],
                'widenedUnionInTable' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding reads PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::WIDENED_UNION, which is declared float|string and written as the int 5: PHP turns it into a float, but PHPStan reads it there as the int. Write the value of WIDENED_UNION as a float.'],
                'widenedComparedInAnInitializer' => ['contracts.unsupported: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding reads PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::WIDENED, which is declared float and written as the int 5: PHP turns it into a float, but PHPStan reads it there as the int. Write the value of WIDENED as a float.'],
                'widenedReadDirectly' => [],
                'notWidenedInTable' => [],
                'widenedCaseValue' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingWidenedCase evaluates all its cases and constants when one is read, and its case B is refused: An initializer in PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingWidenedCase reads PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::WIDENED, which is declared float and written as the int 5: PHP turns it into a float, but PHPStan reads it there as the int. Write the value of WIDENED as a float.'],
            ],
        ]);
    }
    public function testTypesAndUnfolded(): void
    {
        $this->assertOutcomes([
            ConstantTablesTypes::class => [
                'nestedMissingKey' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesNestedMissing evaluates all its cases and constants when one is read, and its constant C is refused: PHPStan cannot compute its initializer (it folds to array<string, mixed>), and PHP fails or runs the error handler when it evaluates it. Fix the initializer, or move the constant out of the enum.'],
                'nestedModuloByZero' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesNestedMod evaluates all its cases and constants when one is read, and its constant C is refused: PHPStan cannot compute its initializer (it folds to array<int, mixed>), and PHP fails or runs the error handler when it evaluates it. Fix the initializer, or move the constant out of the enum.'],
                'typedTableElement' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTyped::TYPED is declared int but its initializer folds to \'str\', so PHP throws a TypeError when it evaluates it. Fix the declared type or the value.'],
                'typedDirect' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTyped::TYPED is declared int but its initializer folds to \'str\', so PHP throws a TypeError when it evaluates it. Fix the declared type or the value.'],
                'typedConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTypedMismatch evaluates all its cases and constants when one is read, and its constant C is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTypedMismatch::C is declared int but its initializer folds to \'str\', so PHP throws a TypeError when it evaluates it. Fix the declared type or the value.'],
                'intWidenedToFloat' => [],
                'caseWrongType' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesCaseWrongType evaluates all its cases and constants when one is read, and its case B is refused: its value is 5, but the enum is backed by string, so PHP throws a TypeError when it evaluates the enum. Fix the value or the backing type.'],
                'caseDuplicate' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesDuplicate evaluates all its cases and constants when one is read, and its case B is refused: it has the same value as case A, so PHP throws an Error when it evaluates the enum. Give each case its own value.'],
            ],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\AnnotatedFinal;
use PhpstanContracts\Tests\Fixtures\BuiltinKinds\BuiltinKindsReader;
use PhpstanContracts\Tests\Fixtures\ConstantFixture;
use PhpstanContracts\Tests\Fixtures\ConstantInitializers;
use PhpstanContracts\Tests\Fixtures\ConstantOutsider;
use PhpstanContracts\Tests\Fixtures\ConstantTables;
use PhpstanContracts\Tests\Fixtures\ConstantTablesFolding;
use PhpstanContracts\Tests\Fixtures\ConstantTablesTypes;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation;
use PhpstanContracts\Tests\Fixtures\GlobalConstantInitializers;
use PhpstanContracts\Tests\Fixtures\LateBinding;
use PhpstanContracts\Tests\Support\MalformedUnicodeEscape;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use PHPStan\Reflection\ReflectionProvider;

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
                'readsADeprecatedConstant' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\DeprecatedLimits::LIMIT is deprecated: reading it triggers a deprecation notice, which runs the error handler. Read a constant that is not deprecated, or write its value as a literal.'],
                'readsAConstantBuiltFromADeprecatedOne' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\DeprecatedLimits::LIMIT is deprecated'],
                'readsAConstant' => [],
                'readsADeprecatedCase' => ['contracts.unsupported: Enum case PhpstanContracts\Tests\Fixtures\Mode::Legacy is deprecated'],
                'matchesADeprecatedCase' => ['contracts.unsupported: Enum case PhpstanContracts\Tests\Fixtures\Mode::Legacy is deprecated'],
                'readsACase' => [],
                'concatenatesAFloatInAConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::LABEL converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'concatenatesADivisionInAConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::THIRD converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'searchesAListWithAFloatLabel' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::LABELS converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'concatenatesAnIntInAConstant' => [],
                'ordersAFloatAndAStringInAConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::ORDERED orders a float and a string that is not numeric, which converts the float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'comparesAFloatAndAStringWithTheSpaceshipInAConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::SORTED orders a float and a string that is not numeric, which converts the float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'ordersAFloatAndAnIntInAConstant' => [],
                'comparesAFloatAndAStringForEqualityInAConstant' => [],
                'masksAFloatInAConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::MASKED converts a float to an int implicitly (a float operand of %, a bitwise operator or a shift, or a float array key or offset), which runs the error handler unless the float holds an integer in the range of int.'],
                'indexesWithAFloatInAConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantInitializers::SECOND converts a float to an int implicitly (a float operand of %, a bitwise operator or a shift, or a float array key or offset), which runs the error handler unless the float holds an integer in the range of int.'],
                'masksAnIntInAConstant' => [],
                'readsTheValueOfAnEnumWithAFloatLabel' => ['contracts.unsupported: ->value of FloatLabel is not supported: Enum PhpstanContracts\\Tests\\Fixtures\\FloatLabel evaluates all its cases and constants when one is read, and its case Third is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\FloatLabel::Third converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
            ],
            GlobalConstantInitializers::class => [
                'readsAGlobalConstantThatPrintsAFloat' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::LABEL reads the global constant PhpstanContracts\\Tests\\Fixtures\\PRINTED, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'concatenatesAGlobalConstantThatPrintsAFloat' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::SUFFIXED reads the global constant PhpstanContracts\\Tests\\Fixtures\\PRINTED, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsABoolThatComparesAPrintedFloat' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::SHORT reads the global constant PhpstanContracts\\Tests\\Fixtures\\PRINTS_SHORT, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsABoolThatOrdersAFloatAndAString' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::ORDERED reads the global constant PhpstanContracts\\Tests\\Fixtures\\ORDERS_A_PRINTED_FLOAT, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAGlobalConstantThatMasksAFloat' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::MASKED reads the global constant PhpstanContracts\\Tests\\Fixtures\\MASKS_A_FLOAT, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAConstantDefinedByDefine' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::DEFINED reads the global constant PRINTED_BY_DEFINE, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsTheValueOfAnEnumCaseSetByAGlobalConstant' => ['contracts.unsupported: ->value of GlobalLabel is not supported: Enum PhpstanContracts\\Tests\\Fixtures\\GlobalLabel evaluates all its cases and constants when one is read, and its case Printed is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\GlobalLabel::Printed reads the global constant PhpstanContracts\\Tests\\Fixtures\\PRINTED, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAGlobalIntConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::WEEK reads the global constant PhpstanContracts\\Tests\\Fixtures\\SEVEN, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAGlobalConstantThatPrintsAnInt' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::PREFIX reads the global constant PhpstanContracts\\Tests\\Fixtures\\NUMBERED_PREFIX, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAConstantOnlyKnownAtRuntime' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\GlobalConstantInitializers::RUNTIME reads the global constant PhpstanContracts\\Tests\\Fixtures\\DEFINED_AT_RUNTIME, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'typesAParameterWithAConstantOnlyKnownAtRuntime' => ['contracts.unsupported: reads the constant PhpstanContracts\\Tests\\Fixtures\\DEFINED_AT_RUNTIME, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run'],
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
                'readsADeprecatedCaseValue' => ['contracts.unsupported: Enum case PhpstanContracts\\Tests\\Fixtures\\TableMode::Legacy is deprecated: reading it triggers a deprecation notice, which runs the error handler. Use a case that is not deprecated.'],
                'readsAValueThatPrintsAFloat' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::PRINTED_VALUE converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'readsAFloatKey' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::FLOAT_KEY converts a float to an int implicitly (a float operand of %, a bitwise operator or a shift, or a float array key or offset), which runs the error handler unless the float holds an integer in the range of int.'],
                'readsAWholeFloatKey' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::WHOLE_FLOAT_KEY converts a float to an int implicitly (a float operand of %, a bitwise operator or a shift, or a float array key or offset), which runs the error handler unless the float holds an integer in the range of int.'],
                'readsAGlobalConstantThatPrintsAFloat' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::OF_GLOBAL reads the global constant PhpstanContracts\\Tests\\Fixtures\\PRINTED, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAGlobalConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::OF_SEVEN reads the global constant PhpstanContracts\\Tests\\Fixtures\\SEVEN, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAConstantOnlyKnownAtRuntime' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTables::OF_RUNTIME reads the global constant PhpstanContracts\\Tests\\Fixtures\\DEFINED_AT_RUNTIME, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time.'],
                'readsAnotherClassPrivateTable' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\DeprecatedTableMembers::HIDDEN is not accessible here.'],
                'readsAnOwnTable' => [],
            ],
        ]);
    }

    public function testTableFolding(): void
    {
        $this->assertOutcomes([
            ConstantTablesFolding::class => [
                'negativeThenAutomatic' => ['contracts.undefinedKey: `self::NEGATIVE_THEN_AUTO[0]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null.'],
                'negativeThenAutomaticCount' => [],
                'negativeThenSpread' => ['contracts.undefinedKey: `self::NEGATIVE_THEN_SPREAD[0]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null.'],
                'negativeThenSpreadConstant' => ['contracts.undefinedKey: `self::NEGATIVE_THEN_SPREAD_CONSTANT[0]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null.'],
                'negativeThenNestedSpread' => [],
                'misfoldedPick' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::PICK reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'stringSpread' => [],
                'plusOnTables' => [],
                'overflowingKey' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 3\')] can be violated.'],
                'nullKey' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::NULL_KEY uses null as an array key, which PHP 8.5 reports as deprecated, running the error handler.'],
                'allKeyed' => [],
                'searchesAnOverflowingTable' => [],
                'notATable' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OS reads PHP_OS, the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is \'Linux\', \'Darwin\' or \'Windows\' on the systems the proofs cover.'],
                'writesToACopyOfATable' => [],
                'enumValue' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnum evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnum::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'enumValueOfConstant' => ['contracts.unsupported: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnum::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'maxThenSpread' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::MAX_THEN_SPREAD adds an element without a key after the key PHP_INT_MAX, so PHP throws an Error: the next element is already occupied.'],
                'siblingCase' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnum evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnum::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'siblingIntCase' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingInts evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingInts::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'plainConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingReadConst evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingReadConst::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'caseWithMisfoldedConstant' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling::C reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'fromWithMisfoldedConstant' => ['contracts.unsupported: ConstantTablesFoldingConstSibling::from() is not supported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling::C reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'tryFromWithMisfoldedConstant' => ['contracts.unsupported: ConstantTablesFoldingConstSibling::tryFrom() is not supported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingConstSibling::C reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'deprecatedConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingDeprecatedConst evaluates all its cases and constants when one is read, and its constant D is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'deprecatedConstantOfInterface' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingInterfaceSibling evaluates all its cases and constants when one is read, and its constant FROM_IFACE is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'enumCaseInTable' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnumB evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingEnumB::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'siblingDeprecated' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingDeprecated evaluates all its cases and constants when one is read, and its case A is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFolding::OLD is deprecated: reading it triggers a deprecation notice, which runs the error handler.'],
                'enumWithoutCases' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingNoCase evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingNoCase::C reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'siblingMissingKey' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingMissingKey evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingMissingKey::C reads the key \'nope\' of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'siblingModuloByZero' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingModZero evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingModZero::C takes a modulo by zero, so PHP throws a DivisionByZeroError.'],
                'siblingCaseMissingKey' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingCaseMissing evaluates all its cases and constants when one is read, and its case B is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingCaseMissing::B reads the key \'nope\' of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'traitConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingWithTrait evaluates all its cases and constants when one is read, and its constant TC is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingWithTrait::TC reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'privateConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingPrivConst evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingPrivConst::C reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'widenedInTable' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 5\')] can be violated.'],
                'widenedUnionInTable' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 5\')] can be violated.'],
                'widenedComparedInAnInitializer' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === true\')] can be violated.'],
                'widenedReadDirectly' => [],
                'notWidenedInTable' => [],
                'widenedCaseValue' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesFoldingWidenedCase evaluates all its cases and constants when one is read, and its case B is refused: its value is 5.0, but the enum is backed by int, so PHP throws a TypeError when it evaluates the enum.'],
            ],
        ]);
    }
    public function testTypesAndUnfolded(): void
    {
        $this->assertOutcomes([
            ConstantTablesTypes::class => [
                'nestedMissingKey' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesNestedMissing evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesNestedMissing::C reads the key \'nope\' of an array that does not have it: PHP raises the warning "Undefined array key" and uses null.'],
                'nestedModuloByZero' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesNestedMod evaluates all its cases and constants when one is read, and its constant C is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesNestedMod::C takes a modulo by zero, so PHP throws a DivisionByZeroError.'],
                'typedTableElement' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTyped::TYPED is declared int but its value is \'str\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'typedDirect' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTyped::TYPED is declared int but its value is \'str\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'typedConstantOfEnum' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTypedMismatch evaluates all its cases and constants when one is read, and its constant C is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesTypedMismatch::C is declared int but its value is \'str\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'intWidenedToFloat' => [],
                'caseWrongType' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesCaseWrongType evaluates all its cases and constants when one is read, and its case B is refused: its value is 5, but the enum is backed by string, so PHP throws a TypeError when it evaluates the enum. Fix the value or the backing type.'],
                'caseDuplicate' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantTablesTypesDuplicate evaluates all its cases and constants when one is read, and its case B is refused: it has the same value as case A, so PHP throws an Error when it evaluates the enum. Give each case its own value.'],
            ],
        ]);
    }

    /**
     * The kind of a built-in constant that a typed constant reads comes from php-src, not from the PHP that runs
     * the analysis: PHP_ZTS, an int on PHP 8.3 and a bool from 8.4, is refused on every PHP (the 8.3 analysis
     * used to prove the read of A, while PHP 8.4 and 8.5 stop on loading the file).
     */
    public function testZtsHolderIsRefusedWhateverPhpRunsTheAnalysis(): void
    {
        $this->assertOutcomes([
            BuiltinKindsReader::class => [
                'constantNextToABuildConstant' => ['contracts.unsupported: PHP_ZTS'],
                'constantNextToBuiltInConstantsOfOneKind' => [],
            ],
        ]);
    }
    /**
     * Each constant is evaluated by the extension as PHP evaluates it, and accepted only when that
     * evaluation is exact and the files PHP compiles and includes for the read cannot fail.
     */
    public function testEvaluation(): void
    {
        // php-parser 5.10.0 rejects "\u{zz}" with a parse error, as PHP does. The extension then cannot read the file
        // of CeEscape, and whether PHPStan still knows the class depends on its version (2.3.6 does, 2.4.0 does not):
        // a refusal either way. php-parser 5.9.0 reads the escape, and the extension refuses it. For 5.10.0, the
        // contract that holds the escape is not valid PHP.
        $invalidEscape = match (true) {
            !MalformedUnicodeEscape::parserRejects() => 'contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeEscape when it loads that class, and part of that file is refused: The string on line 14 holds the escape \\u{...} without hex digits, which PHP rejects with a parse error for the whole file.',
            self::getContainer()->getByType(ReflectionProvider::class)->hasClass('PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeEscape') => 'contracts.unsupported: CeEscape.php: the file cannot be read. Declare PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeEscape once, unconditionally.',
            default => 'contracts.unsupported: Class PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeEscape cannot be resolved.',
        };
        $this->assertOutcomes([
            ConstantEvaluation::class => [
                'tableReadIsRefuted' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 5\')] can be violated.'],
                'listReadIsRefuted' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 5\')] can be violated.'],
                'identityInAnInitializerIsRefuted' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === true\')] can be violated.'],
                'typedSumIsRefused' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeBcPlus::PLUS is declared int but its value is 6.0: PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'enumBackingIsRefused' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeEi evaluates all its cases and constants when one is read, and its case B is refused: its value is 5.0, but the enum is backed by int, so PHP throws a TypeError when it evaluates the enum.'],
                'floatToStringIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeBig::S converts a float to a string, whose digits depend on the precision ini setting, which is not modelled.'],
                'widenedReadDirectly' => [],
                'typedSiblingFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeLz when it loads that class, and part of that file is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeLz::B is declared int but its value is \'str\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'arrayKeyFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeIk when it loads that class, and part of that file is refused: The array literal on line 11 uses an array as an array key: PHP stops with "Illegal offset type", for the whole file when it computes the key while compiling.'],
                'bodyLiteralFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeBody when it loads that class, and part of that file is refused: The array literal on line 17 uses an array as an array key: PHP stops with "Illegal offset type", for the whole file when it computes the key while compiling.'],
                'globalConstantFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeGlobal when it loads that class, and part of that file is refused: The initializer of constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CE_GLOBAL runs when PHP includes the file, and is refused: The initializer of constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CE_GLOBAL takes a modulo by zero, so PHP throws a DivisionByZeroError.'],
                'topLevelCodeFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeTopThrow when it loads that class, and part of that file is refused: The statement on line 7 runs when PHP includes the file, and the extension does not evaluate statements: it can throw, run the error handler, load other classes, or stop the file before a class declared after it.'],
                'invalidEscapeFailsTheFile' => [$invalidEscape],
                'forwardNeedFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeForward when it loads that class, and part of that file is refused: The class PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeForwardChild needs PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeForwardMiddle, which is declared later in the same file, so PHP may not have declared PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeForwardMiddle yet when it reaches that point, and then throws a "not found" Error while it includes the file.'],
                'traitConflictFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeTraitConflict when it loads that class, and part of that file is refused: PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeTraitConflict gets the constant X both from PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeTraitConflict itself and from the trait PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeConflictTrait: when PHP composes PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeTraitConflict from its traits, it evaluates and compares the two definitions and stops with a fatal error if they differ, and when one comes from the parent class, PHP 8.3 keeps the parent\'s definition and PHP 8.5 the trait\'s.'],
                'ambiguousConstantFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeAmbiguous when it loads that class, and part of that file is refused: The class PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeAmbiguous inherits both PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeAmbiguousParent::X and PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeAmbiguousIface::X, which PHP rejects as ambiguous when it declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeAmbiguous.'],
                'traitCollisionFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCollision when it loads that class, and part of that file is refused: The class PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCollision gets the method m() from both PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCollisionA and PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCollisionB, which PHP rejects with a fatal error when it declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCollision.'],
                'traitDiamondIsAccepted' => [],
                'inheritedMethodNextToAnInterfaceFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeInheritedVsInterface when it loads that class, and part of that file is refused: The class PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeInheritedVsInterface inherits the method m() from PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeOpenBase and gets it from PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeMethodIface, which PHP checks when it declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeInheritedVsInterface, and can reject with a fatal error, in a way the extension does not model.'],
                'nanArrayIdentityIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeNan::B compares arrays that hold NAN with ===: PHP answers true when both are the same array in memory and compares the elements otherwise, which the extension does not model.'],
                'overflowingOctalIsReadAsPhpDoes' => [],
                'overflowingOctalIsNotPhpParsersValue' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result === 3.380765108269011E+20\')] can be violated.'],
                'overflowingOctalInABody' => [],
                'intPower' => [],
                'floatPowerIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeLiteral::RATE raises to a power whose result is a float, which PHP computes with the C library of the machine it runs on, so it can differ in the last digit between platforms.'],
                'traitConstantInAClassWhereItFits' => [],
                'traitConstantInAClassWhereItDoesNotFit' => ['contracts.unsupported: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeScopedBreaks::C is declared int but its value is 2.5: PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'traitSelfIsTheFirstUsingClass' => [],
                'traitSelfIsTheSecondUsingClass' => [],
                'privateConstantOfAnotherClassIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CePr::R reads the private constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CePv::H, which PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CePr cannot access, so PHP throws an Error.'],
                'unaryPlusOnNegativeZeroIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeUPlus::P applies unary + to -0.0, which PHP evaluates to 0.0 or -0.0 depending on when the class is compiled.'],
                'staticCallLoadsTheParentFile' => ['contracts.unsupported: The call to PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeM::f() cannot be verified: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeMBase when it loads that class, and part of that file is refused: Constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeMBase::X is declared int but its value is \'str\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'newEvaluatesEveryConstant' => ['contracts.unsupported: Cannot instantiate CeD2: PHP evaluates every constant and property default of PhpstanContracts\\Tests\\Fixtures\\CeD2, its parents, interfaces and traits when it creates an object, and Constant PhpstanContracts\\Tests\\Fixtures\\CeD2::B is declared int but its value is \'str\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling.'],
                'enumOfTheVerifiedFile' => [],
                'automaticKeyAfterANegativeKey' => [],
                'keyAfterANegativeKey' => [],
                'plusKeepsTheLeftKeysFirst' => [],
                'plusAddsTheMissingKeys' => [],
                'floatsOfATable' => [],
                'nanOfATable' => [],
                'keyOfAnIntUnderCoalesceIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeTables::INT_KEY reads a key of an int under ??, which is not part of the verified subset.'],
                'constantOfABuiltInClassIsRefused' => ['contracts.unsupported: Constant DateTimeInterface::ATOM belongs to a class built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.'],
                'mathConstant' => [],
                'intSize' => [],
                'floatDigits' => [],
                'mathConstantInArithmetic' => [],
                'platformConstantIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeBuiltins::OS reads PHP_OS, the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is \'Linux\', \'Darwin\' or \'Windows\' on the systems the proofs cover.'],
                'invalidEscapeInAContractIsRejected' => [MalformedUnicodeEscape::parserRejects() ? 'contracts.invalidContract: Contract expression `$result === "\\u{zz}"` is not valid PHP: Invalid UTF-8 codepoint escape sequence' : 'contracts.unsupported: The string "\\u{zz}" holds the escape \\u{...} without hex digits, which PHP rejects with a parse error for the whole file.'],
                'tryFromOfAnEnumWithoutCases' => ['contracts.unsupported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeNoCases has no cases, so no value of it exists, and the extension models an enum through its cases. Add a case to PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeNoCases, or keep it out of verified code.'],
                'caseNamedLikeAnInterfaceConstant' => [],
                'parameterOfAnEnumWithACaseNamedLikeAConstant' => ['contracts.ensuresViolated: Counterexample: $e = CeCaseNamedTwo::A => $result = CeCaseNamedTwo::A'],
                'tryFromOfACaseNamedLikeAConstant' => [],
                'valueOfACaseNamedLikeAConstant' => [],
                'fullyQualifiedNameEndingInABuiltIn' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeQualifiedUndefined::FULLY reads the constant Nope\\PHP_INT_MAX, which is not the built-in constant PHP_INT_MAX: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \\PHP_INT_MAX to read the built-in constant.'],
                'relativeNameEndingInABuiltIn' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeQualifiedUndefined::RELATIVE reads the constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\NAN, which is not the built-in constant NAN: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \\NAN to read the built-in constant.'],
                'qualifiedNameOfADeclaredConstant' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeQualifiedDeclared::QUALIFIED reads the global constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\Sub\\M_PI, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.'],
                'importedConstantNamedLikeABuiltIn' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeImported::X reads the global constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\Sub\\INF, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.'],
                'builtInImportedUnderAnotherName' => [],
                'caseOfAQualifiedNameEndingInABuiltIn' => ['contracts.unsupported: CeQualifiedCase::tryFrom() is not supported: Enum PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeQualifiedCase evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeQualifiedCase::A reads the constant Nope\\PHP_INT_MAX, which is not the built-in constant PHP_INT_MAX: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \\PHP_INT_MAX to read the built-in constant.'],
                'globalConstantOfAQualifiedNameFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeQualifiedGlobal when it loads that class, and part of that file is refused: The initializer of constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CE_QUALIFIED runs when PHP includes the file, and is refused: The initializer of constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CE_QUALIFIED reads the constant Nope\\PHP_INT_MAX, which is not the built-in constant PHP_INT_MAX: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \\PHP_INT_MAX to read the built-in constant.'],
                'qualifiedNameEndingInABuiltInInABody' => ['contracts.unsupported: Constant Nope\\PHP_INT_MAX is not part of the verified subset: it is not the built-in constant PHP_INT_MAX. PHP reads a qualified, relative or imported name in its own namespace only'],
                'importOfADeclaredNameFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeNameInUse when it loads that class, and part of that file is refused: The import of PhpstanContracts\\Tests\\Fixtures\\Other\\CE_IN_USE on line 7 as CE_IN_USE names the constant PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CE_IN_USE that the file declares on line 10, so PHP stops the whole file with a fatal error: the name is already in use. Rename the import or the declaration.'],
                'numericStringOperandIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeOperand::PLUS applies + to a string and an int: in a constant, + is only supported on ints and floats, or on two arrays. Write the number.'],
                'arrayInAConcatenationIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeConcatOperand::S applies . to a string and an array: in a constant, . is only supported on ints, strings, bools and null. Write the string.'],
                'cycleThroughAnotherClassIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCycleA::X refers to itself through PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCycleB::Y, so PHP throws an Error. Break the cycle.'],
                'cycleFromTheOtherEndIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCycleB::Y refers to itself through PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCycleA::X, so PHP throws an Error. Break the cycle.'],
                'constantThatReadsItselfIsRefused' => ['contracts.unsupported: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeCycleA::S reads itself, so PHP throws an Error. Break the cycle.'],
                'importUnderAReservedNameFailsTheFile' => ['contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeReservedImport when it loads that class, and part of that file is refused: The import of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeV on line 7 takes the name int, which PHP reserves, so PHP stops the whole file with a fatal error. Import it under another name.'],
            ],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Smt\RecordSort;
use PhpstanContracts\Smt\SmtName;
use PhpstanContracts\Smt\ShapeSort;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\UnionMember;
use PhpstanContracts\Smt\UnionSort;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\StringType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;

/**
 * Maps a PHPStan type, including PHPDoc ranges, to an SMT sort and its domain.
 *
 * Supported: int, bool, float, string, enums, readonly data classes, lists, array
 * shapes with string keys, and any of those made nullable.
 */
final class TypeMapper
{
    private const DECLARED_TWICE = 'under conditions that only running the file decides, so the constructor that runs is not known. Build a class declared once';

    /** @var list<string> */
    private array $building = [];

    private ?VerificationRejected $recursion = null;

    /** The latest rejection of a restricted int next to a float in an input: a union around it keeps that reason instead of a generic one. */
    private ?VerificationRejected $restrictedInt = null;

    /** How many unions, lists, maps and shapes enclose the type being mapped: a date is only modelled outside them. */
    private int $nesting = 0;

    /** Whether the type being mapped is the parameter of a called method, where an object shape is passed on as it is (see {@see self::mapCalleeParameter()}). */
    private bool $calleeParameter = false;

    /** How many properties a message names before it counts the rest. */
    private const LISTED_PROPERTIES = 5;
    private const SUPPORTED_TYPES = 'int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read';
    private const SUPPORTED_CLASSES = 'the supported types are ' . self::SUPPORTED_TYPES;

    public function __construct(
        private readonly EnumRegistry $enums,
        private readonly Lookups $lookups,
        private readonly SourceFiles $sources,
        private readonly PhpDocReads $phpDocs,
    ) {
    }

    /**
     * The type of a parameter of a method that the verified method calls, whose body is translated in its place. An
     * object shape is accepted there: the argument is a value of the caller, which the callee reads as the caller
     * would, since a verified body writes no property and cannot return an object shape or compare it by identity.
     */
    public function mapCalleeParameter(Type $type, int $line): VarSpec
    {
        $this->calleeParameter = true;
        try {
            return $this->map($type, $line);
        } finally {
            $this->calleeParameter = false;
        }
    }

    /**
     * @param bool $input true when the type describes a value the caller supplies (a parameter or a
     *                    data class property): PHP never converts the values of an array, so a `float`
     *                    field of a shape may hold an int there.
     */
    public function map(Type $type, int $line, bool $input = false): VarSpec
    {
        // A class named in the type decides what the type is, even when the type is rejected.
        foreach ($type->getReferencedClasses() as $referenced) {
            $this->lookups->hasClass($referenced);
        }

        // typeOnly() would print an array shape as array<string, int>, without its keys.
        $bare = TypeCombinator::removeNull($type);
        $description = $type->describe(match (true) {
            $bare->isArray()->yes() => VerbosityLevel::value(),
            self::describesValue($bare) => VerbosityLevel::precise(),
            default => VerbosityLevel::typeOnly(),
        });

        if (TypeCombinator::containsNull($type) && !$type->isNull()->yes()) {
            $inner = $this->map(TypeCombinator::removeNull($type), $line, $input);

            return new VarSpec(Sort::nullable($inner->sort), inner: $inner, description: $description);
        }

        if ($type instanceof ConstantFloatType) {
            throw $this->floatLiteral($description, $line);
        }

        if ($type instanceof UnionType) {
            return $this->mapUnion($type, $description, $line, $input);
        }

        if ($type instanceof IntegerRangeType) {
            return new VarSpec(Sort::int(), $type->getMin(), $type->getMax(), description: $description);
        }

        if ($type instanceof ConstantIntegerType) {
            return new VarSpec(Sort::int(), $type->getValue(), $type->getValue(), description: $description);
        }

        if ($type->isInteger()->yes()) {
            return new VarSpec(Sort::int(), description: $description);
        }

        if ($type->isBoolean()->yes()) {
            return new VarSpec(Sort::bool(), description: $description, constant: $type->isTrue()->yes() ? true : ($type->isFalse()->yes() ? false : null));
        }

        if ($type->isFloat()->yes()) {
            return new VarSpec(Sort::float(), description: $description);
        }

        if ($type->isString()->yes()) {
            return $this->mapString($type, $description);
        }

        if ($type->isArray()->yes()) {
            return $this->mapArray($type, $description, $line, $input);
        }

        $enumCase = $type->getEnumCaseObject();
        if ($enumCase !== null) {
            $enum = $this->mapClass($enumCase->getClassName(), $line);

            return new VarSpec($enum->sort, description: $description, constant: $enumCase->getEnumCaseName());
        }

        $classNames = $type->getObjectClassNames();
        // Only an object shape alone is modelled, not its intersection with a class, which this test tells apart.
        if ($type instanceof \PHPStan\Type\ObjectShapeType) { // @phpstan-ignore phpstanApi.instanceofType
            return $this->mapObjectShape($type, $description, $line, $input);
        }
        if (count($classNames) === 1) {
            return $this->mapClass($classNames[0], $line, $input && $this->nesting === 0);
        }

        throw $this->unsupported($description, $line);
    }

    /** @var list<string> the string types whose every property is one of the {@see StringFact}s, or non-empty */
    private const VALUE_STRING_TYPES = ['string', 'non-empty-string', 'non-falsy-string', 'truthy-string', 'lowercase-string', 'uppercase-string', 'numeric-string', 'decimal-int-string', 'non-decimal-int-string'];

    /**
     * @template T
     * @param callable(): T $map
     * @return T
     */
    private function nested(callable $map): mixed
    {
        $this->nesting++;
        try {
            return $map();
        } finally {
            $this->nesting--;
        }
    }

    private static function describesValue(Type $type): bool
    {
        return $type instanceof UnionType
            || $type->isConstantScalarValue()->yes()
            || $type->getEnumCaseObject() !== null
            || ($type->isString()->yes() && $type::class !== StringType::class);
    }

    private function floatLiteral(string $description, int $line): VerificationRejected
    {
        return new VerificationRejected(
            sprintf("Type %s is not supported in verified methods: a float literal type is not modelled, and PHPStan does not tell 0.0 from -0.0. Declare float and state the value with a contract, such as #[Ensures('\$result === 1.5')], or a range, such as #[Ensures('\$result >= 0.0 && \$result <= 1.0')].", $description),
            $line,
        );
    }

    /**
     * A union whose members all map to one sort ('EUR'|'USD', int<0, 10>|int<20, 30>, Status::Paid|Status::Shipped)
     * is that sort with one alternative per member. A union of several sorts (int|float, float|string, int|false,
     * Kg|Lb) is a tagged union with one member per sort, and one alternative per PHPDoc member inside a sort.
     */
    private function mapUnion(UnionType $type, string $description, int $line, bool $input): VarSpec
    {
        foreach ($type->getTypes() as $member) {
            if ($member instanceof ConstantFloatType) {
                throw $this->floatLiteral($description, $line);
            }
        }

        /** @var array<string, list<VarSpec>> $groups the members that map to the same sort, by sort */
        $groups = [];
        foreach ($type->getTypes() as $member) {
            try {
                $spec = $this->nested(fn (): VarSpec => $this->map($member, $line, $input));
            } catch (VerificationRejected $unsupported) {
                if ($unsupported === $this->recursion || $unsupported === $this->restrictedInt) {
                    throw $unsupported;
                }

                throw new VerificationRejected(
                    sprintf(
                        'Type %s is not supported in verified methods: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not %s.',
                        $description,
                        $member->describe(VerbosityLevel::value()),
                    ),
                    $line,
                );
            }
            if ($spec->sort->isNullable() || $spec->sort->isUnion() || $spec->sort->isArrayLike() || $spec->sort->record?->objectShape === true) {
                throw new VerificationRejected(
                    sprintf(
                        'Type %s is not supported in verified methods: a union can hold int, float, string, bool, true, false, enums and readonly data classes, not %s.',
                        $description,
                        $member->describe(VerbosityLevel::value()),
                    ),
                    $line,
                );
            }
            $groups[$spec->sort->smt][] = $spec;
        }

        if ($input && isset($groups[Sort::float()->smt], $groups[Sort::int()->smt])) {
            foreach ($groups[Sort::int()->smt] as $spec) {
                if ($spec->min !== null || $spec->max !== null || $spec->alternatives !== []) {
                    // PHPStan lets any int through a float member, so a range or a literal on the int member is not guaranteed.
                    throw $this->restrictedInt = new VerificationRejected(
                        sprintf('Type %s is not supported as an input: PHPStan accepts any int for its float member, so the restriction on its int member is not guaranteed. Declare int|float and state the range with #[Requires], such as #[Requires(\'!is_int($x) || ($x >= 0 && $x <= 10)\')].', $description),
                        $line,
                    );
                }
            }
        }

        /** @var list<VarSpec> $specs one per sort */
        $specs = [];
        /** @var list<UnionMember> $members */
        $members = [];
        foreach ($groups as $group) {
            $sort = $group[0]->sort;
            if ($sort->isBool()) {
                // `true` and `false` together, or a `bool`, are `bool`; one of them alone is a member that holds no payload.
                $constants = [];
                foreach ($group as $spec) {
                    $constants[] = is_bool($spec->constant) ? ($spec->constant ? 'true' : 'false') : 'any';
                }
                $constants = array_values(array_unique($constants));
                if (count($constants) === 1 && $constants[0] !== 'any') {
                    $literal = $constants[0] === 'true';
                    $specs[] = new VarSpec($sort, description: $constants[0], constant: $literal);
                    $members[] = new UnionMember($sort, $literal);
                } else {
                    $specs[] = new VarSpec($sort, description: 'bool');
                    $members[] = new UnionMember($sort);
                }
                continue;
            }

            $refusals = array_values(array_filter(array_map(static fn (VarSpec $spec): ?string => $spec->goalRefusal, $group)));
            $specs[] = count($group) === 1
                ? $group[0]
                : new VarSpec($sort, description: implode('|', array_map(static fn (VarSpec $spec): string => $spec->description, $group)), alternatives: $group, goalRefusal: $refusals[0] ?? null);
            $members[] = new UnionMember($sort);
        }

        if (count($specs) === 1) {
            $only = $specs[0];

            return new VarSpec($only->sort, $only->min, $only->max, description: $description, alternatives: $only->alternatives, facts: $only->facts, constant: $only->constant, nonEmpty: $only->nonEmpty, goalRefusal: $only->goalRefusal);
        }

        // The members are in the canonical order of the sort, and so are their specs.
        $order = array_keys($members);
        usort($order, static fn (int $a, int $b): int => UnionSort::compare($members[$a], $members[$b]));
        $union = new UnionSort(array_map(static fn (int $position): UnionMember => $members[$position], $order));
        $ordered = array_map(static fn (int $position): VarSpec => $specs[$position], $order);
        $refusals = array_values(array_filter(array_map(static fn (VarSpec $spec): ?string => $spec->goalRefusal, $ordered)));

        return new VarSpec(Sort::union($union), description: $description, members: $ordered, goalRefusal: $refusals[0] ?? null);
    }
    /**
     * A string with the facts its accessory types state. Types that say where the string comes from,
     * or that are not made of such facts, are an assumption on an input and cannot be a goal.
     */
    private function mapString(Type $type, string $description): VarSpec
    {
        $constants = $type->getConstantStrings();
        if (count($constants) === 1) {
            return new VarSpec(Sort::string(), description: $description, constant: $constants[0]->getValue());
        }

        $facts = [];
        if ($type->isNonFalsyString()->yes()) {
            $facts[] = StringFact::NonFalsy;
        }
        if ($type->isLowercaseString()->yes()) {
            $facts[] = StringFact::Lowercase;
        }
        if ($type->isUppercaseString()->yes()) {
            $facts[] = StringFact::Uppercase;
        }
        if ($type->isNumericString()->yes()) {
            $facts[] = StringFact::Numeric;
        }
        if ($type->isDecimalIntegerString()->yes()) {
            $facts[] = StringFact::DecimalInt;
        } elseif ($type->isDecimalIntegerString()->no()) {
            $facts[] = StringFact::NonDecimalInt;
        }

        $known = true;
        if ($type::class !== StringType::class) {
            foreach (explode('&', $type->describe(VerbosityLevel::precise())) as $part) {
                if (!in_array(trim($part), self::VALUE_STRING_TYPES, true)) {
                    $known = false;
                }
            }
        }

        $refusal = $known ? null : sprintf(
            'Type %s is not supported as a return type or a property: it states where the string comes from, or what it is used for, not what it holds, which the prover cannot check. Declare string, or a value property such as non-empty-string.',
            $description,
        );

        return new VarSpec(
            Sort::string(),
            nonEmpty: $type->isNonEmptyString()->yes(),
            description: $description,
            facts: $facts,
            goalRefusal: $refusal,
        );
    }

    private function unsupported(string $description, int $line): VerificationRejected
    {
        return new VerificationRejected(
            sprintf(
                'Type %s is not supported in verified methods (supported: %s).',
                $description,
                self::SUPPORTED_TYPES,
            ),
            $line,
        );
    }

    /**
     * An `array{a: T, b: U}` with required string keys is a shape; every other array type
     * is rejected with what to write instead.
     */
    private function mapArray(Type $type, string $description, int $line, bool $input): VarSpec
    {
        $constants = $type->getConstantArrays();
        if (count($constants) > 1) {
            throw $this->unsupported($description, $line);
        }
        if (count($constants) === 0) {
            if ($type->isList()->yes()) {
                return $this->mapList($type, $description, $line, $input);
            }

            return $this->mapMap($type, $description, $line, $input);
        }

        $array = $constants[0];
        $keys = $array->getKeyTypes();
        if ($keys === []) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported: declare list<T> for a list that may be empty.', $description),
                $line,
            );
        }
        $listShape = $this->mapListShape($array, $description, $line, $input);
        if ($listShape !== null) {
            return $listShape;
        }
        $names = [];
        foreach ($keys as $key) {
            $strings = $key->getConstantStrings();
            if (count($strings) !== 1) {
                throw new VerificationRejected(
                    sprintf('Type %s is not supported: array shapes are only supported with string keys. Use array{amount: int, label: string} or a data class.', $description),
                    $line,
                );
            }
            $names[] = $strings[0]->getValue();
        }
        foreach ($array->getOptionalKeys() as $optional) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported: the optional key %s may be missing, which is not modelled. Make the key required, with a nullable value if it can be absent.', $description, $names[$optional] ?? ''),
                $line,
            );
        }

        $specs = [];
        foreach ($array->getValueTypes() as $position => $valueType) {
            $spec = $this->nested(fn (): VarSpec => $this->map($valueType, $line, $input));
            if ($input && self::acceptsIntAsFloat($spec->sort)) {
                throw new VerificationRejected(
                    sprintf('Type %s is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in an array shape, so the field %s may hold an int. Use int (for example cents) or a data class with a native float property.', $description, $names[$position]),
                    $line,
                );
            }
            $specs[$names[$position]] = $spec;
        }
        $declared = array_map(strval(...), array_keys($specs));
        uksort($specs, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
        $shape = ShapeSort::of(array_map(static fn (VarSpec $spec): Sort => $spec->sort, $specs));

        return new VarSpec(Sort::shape($shape, $declared), fields: $specs, description: $description);
    }

    /**
     * `array{T, T}` and the other shapes whose keys are 0 to n - 1 in order, none optional: a list of exactly n elements,
     * as a value the method returns, whose length is then an obligation. Not as an input: PHPStan accepts for it an array
     * with more keys or with its keys in another order, which is not a list. The elements must have one type, since a list
     * has one element type; null for a shape whose keys are not those.
     */
    private function mapListShape(\PHPStan\Type\Constant\ConstantArrayType $array, string $description, int $line, bool $input): ?VarSpec
    {
        foreach ($array->getKeyTypes() as $position => $key) {
            if ($key->getConstantScalarValues() !== [$position]) {
                return null;
            }
        }
        if ($array->getOptionalKeys() !== []) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported: an optional element may be missing, which is not modelled. Declare list<T>, or make every element required, with a nullable type if it can be absent.', $description),
                $line,
            );
        }

        $values = $array->getValueTypes();
        if ($input) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported as an input: PHPStan accepts for it an array with more keys, or with its keys in another order, such as after asort(), so it is not known to be a list. Declare list<T> with #[Requires(\'count($x) === %d\')], or an array shape with string keys.', $description, count($values)),
                $line,
            );
        }
        $first = $values[0]->describe(VerbosityLevel::precise());
        foreach ($values as $value) {
            if ($value->describe(VerbosityLevel::precise()) !== $first) {
                throw new VerificationRejected(
                    sprintf('Type %s is not supported: the elements of a list shape must all have the same type, as in array{?string, ?string}. Use an array shape with string keys, such as array{surname: ?string, count: int}, or a data class.', $description),
                    $line,
                );
            }
        }

        $list = $this->mapList(new \PHPStan\Type\ArrayType(new \PHPStan\Type\IntegerType(), $values[0]), $description, $line, $input);

        return new VarSpec($list->sort, nonEmpty: true, description: $description, element: $list->element, length: count($values));
    }

    /**
     * `list<T>` and `non-empty-list<T>`: keys 0..n-1 in order, every value of one supported type.
     */
    private function mapList(Type $type, string $description, int $line, bool $input): VarSpec
    {
        $elementType = $type->getIterableValueType();
        try {
            $element = $this->nested(fn (): VarSpec => $this->map($elementType, $line, $input));
        } catch (VerificationRejected $unsupported) {
            if ($unsupported !== $this->recursion && $unsupported !== $this->restrictedInt && TypeCombinator::removeNull($elementType) instanceof UnionType) {
                throw new VerificationRejected(
                    sprintf(
                        'Type %s is not supported in verified methods: its elements have type %s, and a list must hold a single supported type (int, bool, float, string, an enum, a readonly data class, an array shape, or a nullable version of these).',
                        $description,
                        $elementType->describe(VerbosityLevel::value()),
                    ),
                    $line,
                );
            }

            throw $unsupported;
        }

        $elementSort = $element->sort->isNullable() && $element->sort->inner !== null ? $element->sort->inner : $element->sort;
        if ($elementSort->isList()) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported yet: a list of lists is not modelled. Use a list of data classes or of array shapes.', $description),
                $line,
            );
        }
        if ($elementSort->isMap()) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported yet: an array of arrays is not modelled. Use an array of data classes or of array shapes.', $description),
                $line,
            );
        }
        if ($input && self::acceptsIntAsFloat($elementSort)) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in a list, so an element may hold an int. Use int (for example cents) or a list of data classes with a native float property.', $description),
                $line,
            );
        }

        return new VarSpec(
            Sort::list($element->sort),
            nonEmpty: $type->isIterableAtLeastOnce()->yes(),
            description: $description,
            element: $element,
        );
    }

    /**
     * `array<string, V>`, `array<int, V>` and `non-empty-array<…>`: an ordered map whose keys are all of one
     * type that PHP keeps as it is (see {@see \PhpstanContracts\Translate\MapKeys}) and whose values are all of
     * one supported type.
     */
    private function mapMap(Type $type, string $description, int $line, bool $input): VarSpec
    {
        $keyType = $type->getIterableKeyType();
        if (!$keyType->isInteger()->yes() && !$keyType->isString()->yes()) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported in verified methods: declare the type of the keys, array<string, V> or array<int, V>.', $description),
                $line,
            );
        }

        try {
            $key = $this->nested(fn (): VarSpec => $this->map($keyType, $line));
        } catch (VerificationRejected $unsupported) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported in verified methods: the keys have type %s, which is not modelled. Declare the keys string, non-empty-string, non-decimal-int-string, a union of string literals, or int.', $description, $keyType->describe(VerbosityLevel::value())),
                $line,
            );
        }
        $refusal = $this->keyRefusal($key);
        if ($refusal !== null) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported in verified methods: %s Declare the keys string, non-empty-string, non-decimal-int-string, a union of string literals, or int.', $description, $refusal),
                $line,
            );
        }

        $valueType = $type->getIterableValueType();
        try {
            $value = $this->nested(fn (): VarSpec => $this->map($valueType, $line, $input));
        } catch (VerificationRejected $unsupported) {
            if ($unsupported !== $this->recursion && $unsupported !== $this->restrictedInt && TypeCombinator::removeNull($valueType) instanceof UnionType) {
                throw $this->mixedMapValues($description, $valueType, $line);
            }

            throw $unsupported;
        }

        $valueSort = self::withoutNull($value->sort);
        if ($valueSort->isList() || $valueSort->isMap() || $valueSort->isEmptyList()) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported yet: an array of arrays is not modelled. Use an array of data classes or of array shapes.', $description),
                $line,
            );
        }
        if ($input && self::acceptsIntAsFloat($valueSort)) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in an array, so a value may hold an int. Use int (for example cents) or a data class with a native float property.', $description),
                $line,
            );
        }

        return new VarSpec(
            Sort::map($key->sort, $value->sort),
            nonEmpty: $type->isIterableAtLeastOnce()->yes(),
            description: $description,
            element: $value,
            key: $key,
        );
    }

    private function mixedMapValues(string $description, Type $valueType, int $line): VerificationRejected
    {
        return new VerificationRejected(
            sprintf(
                'Type %s is not supported in verified methods: its values have type %s, and an array must hold a single supported type (int, bool, float, string, an enum, a readonly data class, an array shape, or a nullable version of these).',
                $description,
                $valueType->describe(VerbosityLevel::value()),
            ),
            $line,
        );
    }

    /**
     * Why a key type is not modelled, or null. PHP turns a decimal int string into an int key, which the
     * model reads exactly, but a key type that promises such a string (`decimal-int-string`, `numeric-string`)
     * describes arrays that PHPStan itself normalises.
     */
    private function keyRefusal(VarSpec $key): ?string
    {
        foreach ($key->alternatives as $alternative) {
            $refusal = $this->keyRefusal($alternative);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        if ($key->sort->isInt() || $key->alternatives !== []) {
            return null;
        }
        foreach ($key->facts as $fact) {
            if ($fact !== StringFact::NonDecimalInt) {
                return sprintf('the key type %s is not modelled.', $key->description);
            }
        }

        return null;
    }

    /**
     * @param bool $opaqueAllowed whether the type is the whole type of a parameter or of a data class property, the only
     *                            places where a date, whose state is not modelled, is read for whether it is null
     */
    /**
     * The PHPDoc of an object shape for a message, with its first properties and the count of the others: a row of a
     * query can have dozens.
     */
    private static function shortObjectShape(\PHPStan\Type\ObjectShapeType $type, string $description): string
    {
        $properties = $type->getProperties();
        if (count($properties) <= self::LISTED_PROPERTIES) {
            return $description;
        }
        $listed = [];
        foreach (array_slice($properties, 0, self::LISTED_PROPERTIES, true) as $name => $propertyType) {
            $listed[] = $name . ': ' . $propertyType->describe(VerbosityLevel::typeOnly());
        }

        return sprintf('object{%s, ...} (%d properties)', implode(', ', $listed), count($properties));
    }

    /**
     * `object{id: int, active: bool}` of PHPDoc, the type of a row that a query builder or json_decode() returns: a record
     * of its properties, read only. PHP does not check the type, and an object of any class can have those properties,
     * so it rests on an assumption, as the PHPDoc type of an array does: the object holds the declared properties, with
     * values of their types, and reading one runs no code (no __get(), no property hook), as for a stdClass.
     */
    private function mapObjectShape(\PHPStan\Type\ObjectShapeType $type, string $description, int $line, bool $input): VarSpec
    {
        $description = self::shortObjectShape($type, $description);
        if (!$input && !$this->calleeParameter) {
            throw new VerificationRejected(
                sprintf('Type %s is only supported where it enters the verified method: as one of its parameters or a parameter of a method it calls, an element of a list or a property of a data class it receives, as the row a query returns. Return a readonly data class or an array shape, or pass the properties the called method needs.', $description),
                $line,
            );
        }
        if ($type->getOptionalProperties() !== []) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported: the optional property %s may be missing, which is not modelled. Make the property required, with a nullable type if it can be null.', $description, (string) $type->getOptionalProperties()[0]),
                $line,
            );
        }
        $specs = [];
        foreach ($type->getProperties() as $name => $propertyType) {
            $name = (string) $name;
            $spec = $this->nested(fn (): VarSpec => $this->map($propertyType, $line, true));
            if (self::acceptsIntAsFloat($spec->sort)) {
                throw new VerificationRejected(
                    sprintf('Type %s is not supported for an input: an object shape has no native types, so PHP does not convert an int to a float, and the property %s may hold an int. Use int (for example cents) or a data class with a native float property.', $description, $name),
                    $line,
                );
            }
            $specs[$name] = $spec;
        }
        if ($specs === []) {
            throw new VerificationRejected(sprintf('Type %s is not supported: an object shape without properties has nothing to model.', $description), $line);
        }
        ksort($specs, SORT_STRING);
        $sorts = array_map(static fn (VarSpec $spec): Sort => $spec->sort, $specs);
        $canonical = implode(',', array_map(static fn (string $name, Sort $sort): string => $name . ':' . $sort->smt, array_keys($sorts), $sorts));
        $record = new RecordSort(
            'object{' . $canonical . '}',
            'O_' . substr(sha1($canonical), 0, 12),
            $sorts,
            null,
            'an object shape describes an object built elsewhere, such as a row of a query',
            objectShape: true,
        );

        return new VarSpec(Sort::record($record), fields: $specs, description: $description);
    }

    public function mapClass(string $className, int $line, bool $opaqueAllowed = false): VarSpec
    {
        $enum = $this->enums->find($className);
        if ($enum !== null) {
            return new VarSpec(Sort::enum($enum), description: $enum->shortName());
        }
        $refusal = $this->enums->refusal($className);
        if ($refusal !== null) {
            throw new VerificationRejected($refusal, $line);
        }

        return $this->mapRecord($className, $line, $opaqueAllowed);
    }

    private function mapRecord(string $className, int $line, bool $opaqueAllowed): VarSpec
    {
        if (!$this->lookups->hasClass($className)) {
            throw new VerificationRejected(sprintf('Class %s cannot be resolved.', $className), $line);
        }

        // Class names are case-insensitive: every spelling of a class is the same record.
        $class = $this->lookups->getClass($className);
        $className = $class->getName();

        if (self::isDate($class)) {
            if (!$opaqueAllowed) {
                throw new VerificationRejected(
                    sprintf('Type %s is not supported here: a date is only modelled as a parameter of the verified method or a property of a data class, of type %1$s or ?%1$s, and only whether it is null and how it compares with another date can be read. Pass what the rule needs, such as a bool or an int, instead.', $class->getDisplayName()),
                    $line,
                );
            }

            return $this->lookups->remember('TypeMapper::dates', $className, static fn (): VarSpec => self::date($class));
        }

        return $this->lookups->remember('TypeMapper::records', $className, function () use ($class, $className, $line): VarSpec {
            if (in_array($className, $this->building, true)) {
                throw $this->recursion = new VerificationRejected(sprintf('Class %s refers to itself; recursive types are not supported.', $className), $line);
            }

            return $this->buildRecord($class, $line);
        });
    }

    /**
     * DateTimeInterface, DateTime, DateTimeImmutable and their subclasses: PHP lets no other class implement DateTimeInterface.
     */
    private static function isDate(ClassReflection $class): bool
    {
        return $class->is(\DateTimeInterface::class);
    }

    /**
     * A date is an instant and nothing else in the model: whether it is null is known, which is exact for `=== null`,
     * `!== null`, `is_null()` and `isset()`, and its place among the other dates, which is all that `<`, `<=`, `>`, `>=`, `==`
     * and `!=` compare: PHP orders two dates of any class and time zone by timestamp, then by microseconds, and no class
     * can change that. Every other read of its state is rejected with the reason.
     *
     * The instant is an int, and only the order of the instants is ever read. So a run is described by any ints in the
     * order of its dates, and the seconds of the years 1 to 9999 are enough of them: 3 * 10^11, more dates than fit in memory.
     * That range leaves out no run, and gives counterexamples that are dates.
     */
    private static function date(ClassReflection $class): VarSpec
    {
        $name = $class->getDisplayName();
        $reason = sprintf('%s is a date, and the proof only knows whether it is null and whether it is before or after another date: its value, its methods and its properties are not modelled. Compare it with null, or with another date using <, <=, >, >=, == or !=, or pass what the rule needs, such as a bool or an int, instead.', $name);
        $record = new RecordSort($class->getName(), 'D_' . SmtName::of($class->getName()), [RecordSort::INSTANT => Sort::int()], null, $reason, opaque: $reason);

        return new VarSpec(Sort::record($record), fields: [RecordSort::INSTANT => new VarSpec(Sort::int(), min: RecordSort::FIRST_INSTANT, max: RecordSort::LAST_INSTANT)], description: $name);
    }

    private function buildRecord(ClassReflection $class, int $line): VarSpec
    {
        $className = $class->getName();
        // The PHPDoc types of its properties can name constants and aliases of other classes.
        $this->phpDocs->record($class, $line, '__construct');

        if ($class->isInterface() || $class->isAbstract() || $class->isAnonymous() || $class->isEnum()) {
            throw new VerificationRejected(
                sprintf('Type %s is not supported: only concrete readonly data classes are.', $className),
                $line,
            );
        }

        $native = $class->getNativeReflection();
        $constructor = $native->getConstructor();
        $this->building[] = $className;
        // The properties of a class are mapped the same way wherever the class itself appears, since the record is memoized.
        $nesting = $this->nesting;
        $this->nesting = 0;

        // A public readonly property cannot change once the object exists, whatever the
        // other properties do, so it is modelled even when the class also holds mutable
        // state, like the properties a framework base class brings in. Reading any other
        // property is rejected, with the reason recorded here.
        try {
            $fieldSpecs = [];
            $unmodelled = [];
            // The public readonly properties that could not be modelled, with their type and the reason.
            $publicReadonly = [];
            foreach ($native->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                $label = sprintf('%s::$%s', $class->getDisplayName(), $property->getName());
                if (!$property->isReadOnly() || !$property->isPublic()) {
                    $unmodelled[$property->getName()] = sprintf(
                        'Property %s must be public and readonly: only immutable data classes are supported.',
                        $label,
                    );
                    continue;
                }
                $declared = $class->getNativeProperty($property->getName());
                $fieldType = $declared->getReadableType();
                // typeOnly() would print an array shape as array<string, int>, without its keys.
                $typeName = $fieldType->describe(TypeCombinator::removeNull($fieldType)->isArray()->yes() ? VerbosityLevel::value() : VerbosityLevel::typeOnly());
                $uninitialized = $this->uninitializedReason($class, $constructor, $property, $label);
                if ($uninitialized !== null) {
                    $unmodelled[$property->getName()] = $uninitialized;
                    $publicReadonly[$property->getName()] = sprintf('$%s (%s): %s', $property->getName(), $typeName, $uninitialized);
                    continue;
                }

                try {
                    $fieldSpec = $this->map($fieldType, $line, true);
                    if (self::acceptsIntAsFloat($fieldSpec->sort) && !$this->convertsToFloat($declared->getNativeType())) {
                        $unmodelled[$property->getName()] = sprintf(
                            'Property %s cannot be read in a verified method: its PHPDoc type is %s but its native type is %s, so an int assigned to it stays an int. Declare %s natively.',
                            $label,
                            $fieldType->describe(VerbosityLevel::typeOnly()),
                            $declared->getNativeType()->describe(VerbosityLevel::typeOnly()),
                            self::withoutNull($fieldSpec->sort)->describe(),
                        );
                        $publicReadonly[$property->getName()] = sprintf('$%s (%s): %s', $property->getName(), $typeName, $unmodelled[$property->getName()]);
                        continue;
                    }
                    $fieldSpecs[$property->getName()] = $fieldSpec;
                } catch (VerificationRejected $unsupported) {
                    // Which class of a cycle is reached first depends on the analysis order,
                    // so a cycle rejects every class in it instead of hiding one field.
                    if ($unsupported === $this->recursion) {
                        throw $unsupported;
                    }
                    $unmodelled[$property->getName()] = sprintf(
                        'Property %s cannot be read in a verified method: %s',
                        $label,
                        $unsupported->getMessage(),
                    );
                    $publicReadonly[$property->getName()] = sprintf('$%s (%s): %s', $property->getName(), $typeName, $unsupported->getMessage());
                }
            }
        } finally {
            array_pop($this->building);
            $this->nesting = $nesting;
        }

        if ($fieldSpecs === []) {
            throw new VerificationRejected($this->noModelledProperty($class, $unmodelled, $publicReadonly), $line);
        }

        [$order, $refusal] = $this->constructorOrder($constructor, $fieldSpecs, $unmodelled);

        $record = new RecordSort(
            $className,
            'R_' . SmtName::of($class->getName()),
            array_map(static fn (VarSpec $spec): Sort => $spec->sort, $fieldSpecs),
            $order,
            $refusal,
            $unmodelled,
        );

        return new VarSpec(
            Sort::record($record),
            fields: $fieldSpecs,
            description: $class->getDisplayName(),
        );
    }

    /**
     * Why a class that has no property to model is not a supported type. What the user can act
     * on comes first: the public readonly properties whose type is not supported, each with its
     * type and reason, and only then the properties that are not public and readonly, which
     * come from a base class as often as not.
     *
     * @param array<string, string> $unmodelled
     * @param array<string, string> $publicReadonly
     */
    private function noModelledProperty(ClassReflection $class, array $unmodelled, array $publicReadonly): string
    {
        $name = $class->getDisplayName();
        $head = sprintf('Type %s is not supported: %s.', $name, self::SUPPORTED_CLASSES);

        if ($unmodelled === []) {
            return sprintf('%s %s has no properties to model.', $head, $name);
        }
        if ($publicReadonly === []) {
            return sprintf('%s %s', $head, reset($unmodelled));
        }

        // The sentence about what is supported is said once, at the head of the message.
        $listed = array_map(
            static fn (string $reason): string => rtrim(str_replace(' ' . self::SUPPORTED_CLASSES . '.', '', $reason), '.'),
            array_slice(array_values($publicReadonly), 0, self::LISTED_PROPERTIES),
        );
        $others = array_keys(array_diff_key($unmodelled, $publicReadonly));

        return sprintf(
            '%s None of the public readonly properties of %s can be modelled: %s%s%s',
            $head,
            $name,
            implode('; ', $listed),
            count($publicReadonly) > count($listed) ? sprintf('; and %d more', count($publicReadonly) - count($listed)) : '',
            $others === [] ? '' : sprintf('. Its properties that are not public and readonly are not modelled either: %s', implode(', ', array_map(static fn (string $other): string => '$' . $other, array_slice($others, 0, self::LISTED_PROPERTIES)))),
        );
    }

    /**
     * Whether PHP turns an int into a float for a value of this sort: it is a float, or a union
     * with a float member and no int member, such as float|string, which receives 5 as 5.0.
     * The conversion belongs to the native type, which is why the PHPDoc type alone is not enough.
     */
    public static function acceptsIntAsFloat(Sort $sort): bool
    {
        $plain = self::withoutNull($sort);
        if ($plain->isFloat()) {
            return true;
        }

        return $plain->union !== null
            && $plain->union->positionOf(Sort::float()) !== null
            && $plain->union->positionOf(Sort::int()) === null;
    }

    private static function withoutNull(Sort $sort): Sort
    {
        return $sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort;
    }


    /**
     * Whether PHP converts an int to a float for a parameter or property of this native type.
     */
    public function convertsToFloat(Type $native): bool
    {
        try {
            return self::acceptsIntAsFloat($this->map($native, 0)->sort);
        } catch (VerificationRejected) {
            return false;
        }
    }

    /**
     * Reading a typed property that no one has set throws an Error. A property promoted by
     * the constructor is set before the constructor body runs, so it is set in every object
     * that the constructor built, provided that every object of the type is built by that
     * constructor: the class is final, or the constructor is, so no subclass constructor
     * can skip it. Objects created without their constructor, through reflection or
     * unserialize(), are outside the guarantee.
     */
    private function uninitializedReason(ClassReflection $class, ?\ReflectionMethod $constructor, \ReflectionProperty $property, string $label): ?string
    {
        if (!$property->isPromoted()) {
            return sprintf(
                'Property %s may be uninitialized: only the properties promoted by the constructor are known to be set in every object.',
                $label,
            );
        }
        if ($constructor === null || $constructor->getDeclaringClass()->getName() !== $property->getDeclaringClass()->getName()) {
            return sprintf(
                'Property %s may be uninitialized: it is promoted by the constructor of %s, which the constructor of %s does not have to call.',
                $label,
                $property->getDeclaringClass()->getName(),
                $class->getDisplayName(),
            );
        }
        if (!$class->isFinalByKeyword() && !$constructor->isFinal()) {
            return sprintf(
                'Property %s may be uninitialized: %s is not final and neither is its constructor, so a subclass constructor can skip the one that sets it. Make the class or the constructor final.',
                $label,
                $class->getDisplayName(),
            );
        }

        return null;
    }

    /**
     * `new X(...)` can be modelled when the constructor only promotes every property
     * and does nothing else: then an instance is exactly its constructor arguments.
     * This checks the parameters, which are part of the signature; the body is checked
     * by {@see constructorBodyRefusal()}.
     *
     * The properties left out of the model keep their default value, or stay uninitialized,
     * and are never read, so they do not change what the instance is.
     *
     * @param array<string, VarSpec> $fields
     * @param array<string, string> $unmodelled
     * @return array{list<string>|null, string|null}
     */
    private function constructorOrder(?\ReflectionMethod $constructor, array $fields, array $unmodelled): array
    {
        if ($constructor === null) {
            return [null, 'it has no constructor'];
        }

        $order = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isPromoted() && isset($unmodelled[$parameter->getName()])) {
                return [null, sprintf('its constructor sets $%s, which is not modelled', $parameter->getName())];
            }
            if (!$parameter->isPromoted() || !isset($fields[$parameter->getName()])) {
                return [null, 'its constructor takes parameters that are not promoted properties'];
            }
            $order[] = $parameter->getName();
        }

        if (count($order) !== count($fields)) {
            return [null, 'its constructor does not set every property'];
        }

        return [$order, null];
    }

    /**
     * Why the body of the constructor of a data class cannot be relied on, or null when
     * it is empty.
     *
     * The constructor can be declared in any file on disk: the file is recorded through
     * {@see SourceFiles}, so the proof is redone when that body changes, which PHPStan does
     * not follow on its own (an exported method keeps its signature, not its body).
     */
    public function constructorBodyRefusal(string $className): ?string
    {
        $constructor = $this->lookups->getClass($className)->getNativeReflection()->getConstructor();
        if ($constructor === null) {
            return 'it has no constructor';
        }
        $declaredIn = $constructor->getFileName();
        if ($declaredIn === false) {
            return 'its constructor is built into PHP or an extension, so there is no body to read';
        }
        if (!is_file($declaredIn)) {
            return sprintf('its constructor is declared in %s, which is not a file on disk, so its body cannot be read and followed for changes', $declaredIn);
        }

        $declaringClass = $constructor->getDeclaringClass();
        $key = $declaringClass->getName();
        // PHPStan reflects the first declaration of a class declared twice in a file, PHP runs the one its
        // conditions pick: the constructor, the destructor and the properties can come from any ancestor.
        $class = $this->lookups->getClass($className);
        $twice = $this->sources->declaredMoreThanOnce($class);
        if (is_string($twice)) {
            return sprintf('%s, so whether it and its ancestors are declared once cannot be checked', $twice);
        }
        if ($twice !== null) {
            [$twiceClass, $twiceFile] = $twice;

            return $twiceClass->getName() === $class->getName()
                ? sprintf('it is declared more than once in %s, %s', $twiceFile, self::DECLARED_TWICE)
                : sprintf('its %s %s is declared more than once in %s, %s', SourceFiles::relation($twiceClass, $class), $twiceClass->getNativeReflection()->getShortName(), $twiceFile, self::DECLARED_TWICE);
        }
        $startLine = (int) $declaringClass->getStartLine();

        return $this->lookups->remember('TypeMapper::constructorBodies', $key, fn (): ?string => $this->readConstructorBody($declaredIn, $key, $startLine));
    }

    private function readConstructorBody(string $file, string $className, int $startLine): ?string
    {
        $statements = $this->sources->tryParse($file);
        if (is_string($statements)) {
            return $statements;
        }

        // By start line too, so that the body read is the one of the class PHPStan reflects.
        $class = null;
        foreach (SourceFiles::declarations($statements, $className) as $declaration) {
            if ($declaration->getStartLine() === $startLine) {
                $class = $declaration;
            }
        }
        $constructor = $class?->getMethod('__construct');

        return match (true) {
            $constructor === null => 'the body of its constructor cannot be found; constructors that come from a trait are not supported',
            $constructor->stmts !== [] => 'its constructor contains logic, which is not verified',
            default => null,
        };
    }
}

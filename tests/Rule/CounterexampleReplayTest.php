<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Attribute\Throws;
use PhpstanContracts\Examples\RealWorld\DiscountSplit;
use PhpstanContracts\Examples\RealWorld\ExchangeRate;
use PhpstanContracts\Examples\RealWorld\OrderLines;
use PhpstanContracts\Examples\RealWorld\OrderTotals;
use PhpstanContracts\Examples\RealWorld\ShippingRates;
use PhpstanContracts\Examples\RealWorld\UnitConversion;
use PhpstanContracts\Examples\RealWorld\VatSplit;
use PhpstanContracts\Tests\Fixtures\CrossFile\CrossFileReplay;
use PhpstanContracts\Tests\Fixtures\ReplayFixture;
use PhpstanContracts\Tests\Fixtures\ReplayStatus;
use PhpstanContracts\Tests\Support\Diagnostic;
use PhpstanContracts\Tests\Support\PhpContract;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * The promise of a counterexample is that it is real. For every refuted method
 * of the fixture, the values in the message are fed to the method in PHP, and PHP
 * must return what the message says and falsify the contract.
 *
 * An instance method of an enum is called on the case that the message gives
 * as `$this`. A precondition of a called method is evaluated on the reported
 * inputs, which the fixture passes to the callee under the same names. A throw
 * that no `#[Throws]` allows must be thrown by PHP, and a `#[Throws]` that the
 * method breaks must see PHP return although its condition holds.
 */
final class CounterexampleReplayTest extends RuleFixtureTestCase
{
    public function testEveryReportedCounterexampleIsReproducedByPhp(): void
    {

        $classes = [ReplayFixture::class, ReplayStatus::class, CrossFileReplay::class];
        $diagnostics = $this->diagnose($classes);
        $replayed = 0;

        foreach ($classes as $class) {
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                // Private methods are the helpers that the refuted methods call.
                if ($method->getDeclaringClass()->getName() !== $class || !$method->isUserDefined() || $method->isPrivate()) {
                    continue;
                }

                $found = $diagnostics[$class][$method->getName()] ?? [];
                self::assertNotSame([], $found, $method->getName() . ' should have been refuted.');

                foreach ($found as $diagnostic) {
                    $this->replay($method, $diagnostic);
                    ++$replayed;
                }
            }
        }

        self::assertGreaterThanOrEqual(20, $replayed);
    }

    /**
     * The loop, list, map and union examples. The solver may print another valid counterexample on another
     * platform, so the test does not pin the values: it replays whichever one is reported.
     */
    public function testEveryExampleCounterexampleIsReproducedByPhp(): void
    {
        $diagnostics = $this->diagnose([DiscountSplit::class, OrderTotals::class, OrderLines::class, VatSplit::class, UnitConversion::class, ExchangeRate::class, ShippingRates::class]);
        $replayed = [];

        foreach ($diagnostics as $class => $methods) {
            foreach ($methods as $name => $found) {
                foreach ($found as $diagnostic) {
                    if (!in_array($diagnostic->identifier, self::REPLAYABLE, true)) {
                        continue;
                    }
                    $this->replay(new ReflectionMethod($class, $name), $diagnostic);
                    $replayed[] = $name . ' ' . $diagnostic->identifier;
                }
            }
        }

        self::assertEqualsCanonicalizing([
            'evenlyBroken contracts.ensuresViolated',
            'cappedByLineBroken contracts.ensuresViolated',
            'firstLineAboveBroken contracts.ensuresViolated',
            'withoutEmptyLinesBroken contracts.ensuresViolated',
            'lineAmountBroken contracts.undefinedKey',
            'withLineBroken contracts.returnType',
            'totalBroken contracts.loopBound',
            'splitBroken contracts.ensuresViolated',
            'toKilogramsBroken contracts.undefinedKey',
            'summaryBroken contracts.intKey',
            'withMarginBroken contracts.ensuresViolated',
            'rateForBroken contracts.undefinedKey',
        ], $replayed);
    }

    /**
     * The diagnostics that replay() knows how to check.
     */
    private const REPLAYABLE = [
        'contracts.ensuresViolated',
        'contracts.returnType',
        'contracts.overflow',
        'contracts.undefinedKey',
        'contracts.intKey',
        'contracts.requiresViolated',
        'contracts.unexpectedThrow',
        'contracts.throwsViolated',
        'contracts.loopBound',
    ];

    private function replay(ReflectionMethod $method, Diagnostic $diagnostic): void
    {
        $label = $method->getName() . ': ' . $diagnostic->message;

        // A `loopBound` diagnostic is about what the proof covers: PHP runs the method fine on the
        // longer list it prints, so there is nothing to falsify.
        if ($diagnostic->identifier === 'contracts.loopBound') {
            $this->addToAssertionCount(1);
            return;
        }

        self::assertDoesNotMatchRegularExpression(
            '/(a list of \d+ elements|an array of \d+ entries) starting with/',
            $diagnostic->message,
            'The counterexample is not replayable: it holds a list or a map too long to print, and the bounded re-run did not shorten it. ' . $label,
        );
        if ($diagnostic->identifier === 'contracts.returnType') {
            $this->replayReturnType($method, $diagnostic, $label);
            return;
        }
        if ($diagnostic->identifier === 'contracts.overflow') {
            [$object, $arguments] = $this->arguments($method, $this->between($diagnostic->message, 'Counterexample: ', '.'), $label);

            try {
                $method->invoke($object, ...$arguments);
                self::fail('PHP did not overflow. ' . $label);
            } catch (TypeError) {
                $this->addToAssertionCount(1);
            }

            return;
        }

        if ($diagnostic->identifier === 'contracts.undefinedKey') {
            $this->replayUndefinedKey($method, $diagnostic, $label);

            return;
        }

        if ($diagnostic->identifier === 'contracts.intKey') {
            $this->replayIntKey($method, $diagnostic, $label);

            return;
        }

        if ($diagnostic->identifier === 'contracts.returnType') {
            $this->replayReturnType($method, $diagnostic, $label);

            return;
        }

        if ($diagnostic->identifier === 'contracts.requiresViolated') {
            $this->replayPrecondition($method, $diagnostic, $label);

            return;
        }

        if ($diagnostic->identifier === 'contracts.unexpectedThrow') {
            $this->replayUnexpectedThrow($method, $diagnostic, $label);

            return;
        }

        if ($diagnostic->identifier === 'contracts.throwsViolated') {
            $this->replayThrowsViolation($method, $diagnostic, $label);

            return;
        }

        self::assertSame('contracts.ensuresViolated', $diagnostic->identifier, $label);

        $parts = $this->parseViolation($diagnostic->message);
        self::assertNotNull($parts, 'The message has an unexpected shape: ' . $label);
        [$contract, $inputs, $shownResult] = $parts;

        [$object, $arguments] = $this->arguments($method, $inputs, $label);
        $actual = $method->invoke($object, ...$arguments);

        self::assertTrue(
            $this->same($this->decode($shownResult, $this->typeName($method->getReturnType()), $label), $actual, $this->returnsOrderedMap($method)),
            sprintf("PHP returns %s, the message says %s.\n%s", var_export($actual, true), $shownResult, $label),
        );

        self::assertFalse(
            PhpContract::evaluate($contract, $method, $object, $arguments, $actual),
            'The contract holds in PHP for the reported inputs, so the counterexample is not one. ' . $label,
        );
    }

    public function testKeyedLiteralsAreReadBackWithTheirKeysAndTheirOrder(): void
    {
        $position = 0;
        $literal = "[5 => 'a', -1 => 'b', 'kg' => 1.0, '01' => 2, 7 => 3]";
        $value = $this->parseValue($literal, $position, 'literal');

        self::assertSame([5 => 'a', -1 => 'b', 'kg' => 1.0, '01' => 2, 7 => 3], $value);
        self::assertSame([5, -1, 'kg', '01', 7], array_keys($value));
        self::assertSame([1 => 1], $this->decode('[1 => 1]', 'array', 'int key'));
        self::assertSame([1.0], $this->decode('[1.0]', 'array', 'float member'));
        self::assertNotSame([1], $this->decode('[1.0]', 'array', 'float member'));
    }

    public function testTheOrderOfAMapIsPartOfItsValueButTheOrderOfAShapeIsNot(): void
    {
        $expected = ['kg' => 1.0, 'g' => 0.001];
        $reordered = ['g' => 0.001, 'kg' => 1.0];

        self::assertTrue($this->same($expected, $expected, true));
        self::assertFalse($this->same($expected, $reordered, true));
        self::assertTrue($this->same($expected, $reordered, false), 'a shape is built in the order of its literal');
        self::assertFalse($this->same([1 => 'a'], ['1' => 'a', 2 => 'b'], true));
        self::assertFalse($this->same([1 => 1], [1 => 1.0], true), '1 and 1.0 are different values');
        self::assertTrue($this->same(['k' => NAN], ['k' => NAN], true), 'the replay compares NAN as the printed value, not as PHP ===');
    }

    /**
     * PHP raises "Undefined array key" for the read, which the error handler of a framework
     * turns into an exception, so the replay turns it into one too.
     */
    private function replayUndefinedKey(ReflectionMethod $method, Diagnostic $diagnostic, string $label): void
    {
        [$object, $arguments] = $this->arguments($method, $this->between($diagnostic->message, 'Counterexample: ', '.'), $label);
        set_error_handler(static function (int $level, string $message): never {
            throw new RuntimeException($message);
        }, E_WARNING);
        try {
            $method->invoke($object, ...$arguments);
            self::fail('PHP read the key without a warning. ' . $label);
        } catch (RuntimeException $warning) {
            self::assertStringContainsString('Undefined array key', $warning->getMessage(), $label);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The key that the counterexample gives is one that PHP turns into an int: the array the method returns,
     * which the declared type says has only string keys, has an int key.
     */
    private function replayIntKey(ReflectionMethod $method, Diagnostic $diagnostic, string $label): void
    {
        [$object, $arguments] = $this->arguments($method, $this->between($diagnostic->message, 'Counterexample: ', '.'), $label);
        $returned = $method->invoke($object, ...$arguments);

        self::assertIsArray($returned, $label);
        $intKeys = array_filter(array_keys($returned), is_int(...));
        self::assertNotSame([], $intKeys, sprintf('PHP kept only string keys in %s. %s', var_export($returned, true), $label));
    }

    /**
     * The method must return the value the message shows, and that value must be outside the declared type.
     */
    private function replayReturnType(ReflectionMethod $method, Diagnostic $diagnostic, string $label): void
    {
        $pattern = '/^The returned value can violate the declared return type `(.*)`\\. Counterexample: (.*) => \\$result = (.*) \\(return at line \\d+\\)\\.$/s';
        if (preg_match($pattern, $diagnostic->message, $matches) !== 1) {
            self::fail('The message has an unexpected shape: ' . $label);
        }
        [, $type, $inputs, $shownResult] = $matches;

        [$object, $arguments] = $this->arguments($method, $inputs, $label);
        $actual = $method->invoke($object, ...$arguments);

        self::assertTrue(
            $this->same($this->decode($shownResult, $this->typeName($method->getReturnType()), $label), $actual, $this->returnsOrderedMap($method)),
            sprintf("PHP returns %s, the message says %s.\n%s", var_export($actual, true), $shownResult, $label),
        );
        self::assertFalse($this->isOfType($actual, $type, $label), sprintf('The value %s is of the declared type %s in PHP. %s', var_export($actual, true), $type, $label));
    }

    /**
     * The declared types of the fixture, in PHP: unions of constants, int ranges and enum cases,
     * and the accessory string types, with the predicates that SemanticsTest compares with the prover.
     */
    private function isOfType(mixed $value, string $type, string $label): bool
    {
        foreach (explode('|', $type) as $member) {
            $holds = true;
            foreach (explode('&', $member) as $part) {
                $holds = $holds && $this->isOfSimpleType($value, trim($part), $label);
            }
            if ($holds) {
                return true;
            }
        }

        return false;
    }

    /**
     * `array<K, V>` and `non-empty-array<K, V>`. PHP turns a string key such as '1' into the int 1, which the
     * model reads back as the same key, so a key is compared as the string it stands for when K is a string type.
     */
    private function isOfArrayType(mixed $value, string $type, string $label): ?bool
    {
        if (preg_match('/^(non-empty-)?array<(.*)>$/s', $type, $parts) !== 1) {
            return null;
        }

        $depth = 0;
        $split = null;
        foreach (str_split($parts[2]) as $position => $character) {
            $depth += $character === '<' ? 1 : ($character === '>' ? -1 : 0);
            if ($character === ',' && $depth === 0) {
                $split = $position;
                break;
            }
        }
        self::assertNotNull($split, 'Cannot read the key type of ' . $type . '. ' . $label);
        $keyType = trim(substr($parts[2], 0, $split));
        $valueType = trim(substr($parts[2], $split + 1));

        if (!is_array($value) || ($parts[1] !== '' && $value === [])) {
            return false;
        }
        foreach ($value as $key => $item) {
            $shown = str_contains($keyType, 'string') ? (string) $key : $key;
            if (!$this->isOfType($shown, $keyType, $label) || !$this->isOfType($item, $valueType, $label)) {
                return false;
            }
        }

        return true;
    }

    private function isOfSimpleType(mixed $value, string $type, string $label): bool
    {
        if (preg_match('/^list<(.*)>$/s', $type, $list) === 1) {
            if (!is_array($value) || !array_is_list($value)) {
                return false;
            }
            foreach ($value as $item) {
                if (!$this->isOfType($item, $list[1], $label)) {
                    return false;
                }
            }

            return true;
        }
        $array = $this->isOfArrayType($value, $type, $label);
        if ($array !== null) {
            return $array;
        }

        if (preg_match('/^int<(-?\\d+), (-?\\d+)>$/', $type, $range) === 1) {
            return is_int($value) && $value >= (int) $range[1] && $value <= (int) $range[2];
        }

        return match (true) {
            $type === 'null' => $value === null,
            $type === 'true' => $value === true,
            $type === 'false' => $value === false,
            $type === 'string' => is_string($value),
            $type === 'float' => is_float($value),
            $type === 'bool' => is_bool($value),
            $type === 'non-empty-string' => is_string($value) && $value !== '',
            $type === 'non-falsy-string' => is_string($value) && $value !== '' && $value !== '0',
            $type === 'lowercase-string' => is_string($value) && strtolower($value) === $value,
            $type === 'uppercase-string' => is_string($value) && strtoupper($value) === $value,
            $type === 'numeric-string' => is_string($value) && is_numeric($value),
            $type === 'decimal-int-string' => is_string($value) && (string) (int) $value === $value,
            $type === 'non-decimal-int-string' => is_string($value) && (string) (int) $value !== $value,
            $type === 'int' => is_int($value),
            preg_match('/^-?\\d+$/', $type) === 1 => $value === (int) $type,
            str_starts_with($type, "'") => $value === $this->decodeString($type),
            str_contains($type, '::') => $this->isEnumCase($value, $type, $label),
            default => self::fail('The declared type ' . $type . ' is not known to the replay. ' . $label),
        };
    }

    private function isEnumCase(mixed $value, string $type, string $label): bool
    {
        $enum = explode('::', $type, 2)[0];
        if (!enum_exists($enum)) {
            self::fail('Unknown enum in ' . $type . '. ' . $label);
        }

        return $value === $this->decodeEnum($enum, $type);
    }

    private function replayPrecondition(ReflectionMethod $method, Diagnostic $diagnostic, string $label): void
    {
        if (preg_match('/#\[Requires\(\'(.*?)\'\)\]/s', $diagnostic->message, $matches) !== 1) {
            self::fail('The message names no precondition: ' . $label);
        }
        [$object, $arguments] = $this->arguments($method, $this->between($diagnostic->message, 'Counterexample: ', '.'), $label);

        self::assertFalse(
            PhpContract::evaluate($matches[1], $method, $object, $arguments, null),
            'The precondition holds in PHP for the reported inputs. ' . $label,
        );
    }

    private function replayUnexpectedThrow(ReflectionMethod $method, Diagnostic $diagnostic, string $label): void
    {
        [$object, $arguments] = $this->arguments($method, $this->between($diagnostic->message, 'Counterexample: ', '.'), $label);

        $thrown = null;
        try {
            $method->invoke($object, ...$arguments);
        } catch (Throwable $exception) {
            $thrown = $exception;
        }
        self::assertNotNull($thrown, 'PHP did not throw. ' . $label);

        // What ThrowPolicy::allowed() computes, evaluated in PHP.
        $covered = false;
        $conditions = true;
        foreach ($method->getAttributes(Throws::class) as $attribute) {
            $throws = $attribute->newInstance();
            $holds = $throws->when === null ? null : PhpContract::evaluate($throws->when, $method, $object, $arguments, null);
            if ($thrown instanceof $throws->class) {
                $covered = true;
                $conditions = $conditions && $holds !== false;
            } elseif ($holds === true) {
                $conditions = false;
            }
        }

        self::assertFalse($covered && $conditions, sprintf('PHP threw %s, which the #[Throws] allow. %s', $thrown::class, $label));
    }

    private function replayThrowsViolation(ReflectionMethod $method, Diagnostic $diagnostic, string $label): void
    {
        $pattern = '/^#\[Throws\(.*::class, when: \'(.*)\'\)\] is violated: the method can return although the condition holds\. Counterexample: (.*) => \$result = (.*) \(return at line \d+\)\.$/s';
        if (preg_match($pattern, $diagnostic->message, $matches) !== 1) {
            self::fail('The message has an unexpected shape: ' . $label);
        }
        [, $when, $inputs, $shownResult] = $matches;

        [$object, $arguments] = $this->arguments($method, $inputs, $label);
        $actual = $method->invoke($object, ...$arguments);

        self::assertTrue(
            $this->same($this->decode($shownResult, $this->typeName($method->getReturnType()), $label), $actual, $this->returnsOrderedMap($method)),
            sprintf("PHP returns %s, the message says %s.\n%s", var_export($actual, true), $shownResult, $label),
        );
        self::assertTrue(
            PhpContract::evaluate($when, $method, $object, $arguments, $actual),
            'The condition of the #[Throws] does not hold in PHP for the reported inputs. ' . $label,
        );
    }

    /**
     * @return array{string, string, string}|null the contract, the inputs and the result, as they are printed
     */
    private function parseViolation(string $message): ?array
    {
        $pattern = '/^Postcondition #\[Ensures\(\'(.*)\'\)\] can be violated\. Counterexample: (.*) => \$result = (.*) \(return at line \d+\)\.$/s';

        if (preg_match($pattern, $message, $matches) !== 1) {
            return null;
        }

        return [$matches[1], $matches[2], $matches[3]];
    }

    /**
     * @return array{object|null, list<mixed>} the object to call the method on, and the arguments
     */
    private function arguments(ReflectionMethod $method, string $inputs, string $label): array
    {
        /** @var list<array{string, string}> $parameters */
        $parameters = array_map(
            fn ($parameter): array => [$parameter->getName(), $this->typeName($parameter->getType())],
            $method->getParameters(),
        );
        if (!$method->isStatic()) {
            array_unshift($parameters, ['this', $method->getDeclaringClass()->getName()]);
        }

        $values = [];
        foreach ($parameters as $index => [$name, $type]) {
            $start = '$' . $name . ' = ';
            self::assertStringStartsWith($start, $inputs, 'Expected ' . $start . ' in ' . $label);
            $inputs = substr($inputs, strlen($start));

            $next = $parameters[$index + 1] ?? null;
            if ($next === null) {
                $literal = $inputs;
                $inputs = '';
            } else {
                $separator = strpos($inputs, ', $' . $next[0] . ' = ');
                self::assertNotFalse($separator, 'Cannot find the next parameter in ' . $label);
                $literal = substr($inputs, 0, $separator);
                $inputs = substr($inputs, $separator + 2);
            }

            $values[] = $this->decode($literal, $type, $label);
        }

        if ($method->isStatic()) {
            return [null, $values];
        }

        $object = array_shift($values);
        self::assertIsObject($object);

        return [$object, $values];
    }

    private function typeName(?ReflectionType $type): string
    {
        return match (true) {
            $type instanceof ReflectionNamedType => $type->getName(),
            $type instanceof ReflectionUnionType => 'union',
            default => 'mixed',
        };
    }

    private function decode(string $literal, string $name, string $label): mixed
    {
        if ($literal === 'null') {
            return null;
        }

        if (enum_exists($name)) {
            return $this->decodeEnum($name, $literal);
        }
        // A union holds a value of any of its members, which the literal itself tells apart: 5, 5.0, 'a', false.
        if ($name === 'array' || $name === 'union' || $name === 'object' || class_exists($name)) {
            $position = 0;
            $value = $this->parseValue($literal, $position, $label);
            $this->skipSpaces($literal, $position);
            self::assertSame(strlen($literal), $position, 'Trailing text after the array literal. ' . $label);

            return $value;
        }

        return match (true) {
            $name === 'bool' => $literal === 'true',
            $name === 'int' => (int) $literal,
            $name === 'float' => match ($literal) {
                'NAN' => NAN,
                'INF' => INF,
                '-INF' => -INF,
                default => (float) $literal,
            },
            $name === 'string' => $this->decodeString($literal),
            default => throw new RuntimeException(sprintf('Cannot decode %s as %s. %s', $literal, $name, $label)),
        };
    }

    /**
     * A recursive-descent reader for the literals the formatter prints, without eval:
     * lists and shapes, strings in both quote styles, null, booleans, NAN and INF, numbers,
     * and enum cases written as `Short::Case`, which belong to the namespace of the fixtures.
     */
    private function parseValue(string $text, int &$position, string $label): mixed
    {
        $this->skipSpaces($text, $position);
        if (substr($text, $position, 9) === '(object) ') {
            // An object shape, printed as the stdClass PHP builds from its properties.
            $position += 9;
            $properties = $this->parseValue($text, $position, $label);
            self::assertIsArray($properties, 'An object shape is printed as (object) [...]. ' . $label);

            return (object) $properties;
        }
        $character = $text[$position] ?? '';
        if ($character === '[') {
            ++$position;
            $items = [];
            while (true) {
                $this->skipSpaces($text, $position);
                if (($text[$position] ?? '') === ']') {
                    ++$position;

                    return $items;
                }
                $value = $this->parseValue($text, $position, $label);
                $this->skipSpaces($text, $position);
                if (substr($text, $position, 2) === '=>') {
                    $position += 2;
                    self::assertTrue(is_string($value) || is_int($value), 'An array key must be a string or an int. ' . $label);
                    $items[$value] = $this->parseValue($text, $position, $label);
                } else {
                    $items[] = $value;
                }
                $this->skipSpaces($text, $position);
                if (($text[$position] ?? '') === ',') {
                    ++$position;
                }
            }
        }
        if ($character === "'" || $character === '"') {
            $start = $position++;
            while (isset($text[$position]) && $text[$position] !== $character) {
                $position += $text[$position] === '\\' ? 2 : 1;
            }
            ++$position;

            return $this->decodeString(substr($text, $start, $position - $start));
        }
        if (preg_match('/\G([A-Z][A-Za-z0-9_]*)\(/', $text, $object, 0, $position) === 1) {
            $position += strlen($object[0]);

            return $this->parseObject($object[1], $text, $position, $label);
        }
        if (preg_match('/\G[A-Za-z0-9_.+\\\\:-]+/', $text, $token, 0, $position) !== 1) {
            self::fail('Cannot read a value at offset ' . $position . '. ' . $label);
        }
        $word = $token[0];
        $position += strlen($word);

        if (str_contains($word, '::')) {
            $enum = 'PhpstanContracts\\Tests\\Fixtures\\' . explode('::', $word, 2)[0];
            self::assertTrue(enum_exists($enum), 'Unknown enum in ' . $word . '. ' . $label);

            return $this->decodeEnum($enum, $word);
        }

        return match (true) {
            $word === 'null' => null,
            $word === 'true' => true,
            $word === 'false' => false,
            $word === 'NAN' => NAN,
            $word === 'INF' => INF,
            $word === '-INF' => -INF,
            strpbrk($word, '.E') !== false => (float) $word,
            default => (int) $word,
        };
    }

    /**
     * A data class literal, `Name(field: value, ...)`, built with its named arguments.
     */
    private function parseObject(string $short, string $text, int &$position, string $label): object
    {
        $class = null;
        foreach (['PhpstanContracts\\Examples\\RealWorld\\', 'PhpstanContracts\\Tests\\Fixtures\\'] as $namespace) {
            if (class_exists($namespace . $short)) {
                $class = $namespace . $short;
                break;
            }
        }
        self::assertNotNull($class, 'Unknown class ' . $short . ' in ' . $label);

        $arguments = [];
        while (true) {
            $this->skipSpaces($text, $position);
            if (($text[$position] ?? '') === ')') {
                ++$position;

                break;
            }
            if (preg_match('/\G([A-Za-z_][A-Za-z0-9_]*): /', $text, $name, 0, $position) !== 1) {
                self::fail('Cannot read a named argument at offset ' . $position . '. ' . $label);
            }
            $position += strlen($name[0]);
            $arguments[$name[1]] = $this->parseValue($text, $position, $label);
            $this->skipSpaces($text, $position);
            if (($text[$position] ?? '') === ',') {
                ++$position;
            }
        }

        return (new ReflectionClass($class))->newInstanceArgs($arguments);
    }

    private function skipSpaces(string $text, int &$position): void
    {
        while (isset($text[$position]) && $text[$position] === ' ') {
            ++$position;
        }
    }

    private function decodeString(string $literal): string
    {
        $body = substr($literal, 1, -1);

        if (str_starts_with($literal, "'")) {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $body);
        }

        return (string) preg_replace_callback(
            '/\\\\(x[0-9A-F]{2}|["\\\\$])/',
            static fn (array $match): string => $match[1][0] === 'x' ? chr((int) hexdec(substr($match[1], 1))) : $match[1],
            $body,
        );
    }

    /**
     * @param class-string<\UnitEnum> $class
     */
    private function decodeEnum(string $class, string $literal): mixed
    {
        [, $case] = explode('::', $literal, 2);

        return (new ReflectionEnum($class))->getCase($case)->getValue();
    }

    /**
     * Whether the method is declared to return an `array<string, V>` or an `array<int, V>`: the order of its
     * keys is part of the value (`===` compares it), unlike the order of an array shape, which is the
     * order the type was written in.
     */
    private function returnsOrderedMap(ReflectionMethod $method): bool
    {
        return preg_match('/@return\s+(?:non-empty-)?array<\s*(?:string|int)\s*,/', (string) $method->getDocComment()) === 1;
    }

    private function same(mixed $expected, mixed $actual, bool $ordered = false): bool
    {
        // A shape is printed in the order of its declared type and built in the order of the literal.
        if (is_array($expected) && is_array($actual)) {
            if (!$ordered && (!array_is_list($expected) || !array_is_list($actual))) {
                ksort($expected);
                ksort($actual);
            }
            if (array_keys($expected) !== array_keys($actual)) {
                return false;
            }
            foreach ($expected as $key => $value) {
                if (!$this->same($value, $actual[$key], $ordered)) {
                    return false;
                }
            }

            return true;
        }
        // Every property, private and protected ones included, as == on objects compares them; floats still compare as in the arms below.
        if (is_object($expected) && is_object($actual)) {
            return $expected::class === $actual::class && $this->same((array) $expected, (array) $actual);
        }
        if (is_float($expected) && is_float($actual) && is_nan($expected) && is_nan($actual)) {
            return true;
        }

        return $expected === $actual;
    }

    private function between(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        self::assertNotFalse($start);
        $start += strlen($from);
        $end = strrpos($text, $to);

        return substr($text, $start, $end === false ? null : $end - $start);
    }
}

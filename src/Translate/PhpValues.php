<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node\Scalar\Float_;
use PhpstanContracts\Exception\InvariantViolation;
use Throwable;

/**
 * Operations on the values of {@see ConstantEvaluator}, each with its operand rule written first.
 *
 * A value is an int, a float (any bit pattern), a string, a bool, null, an {@see EnumCaseValue}, or a PHP
 * array of values whose keys PHP normalised. The arithmetic itself is the host PHP's, run inside
 * {@see host()}; the rules keep out every operand for which PHP raises a diagnostic, throws, depends on
 * an ini setting or on the order in which classes are compiled, or calls the C math library.
 */
final class PhpValues
{
    public const MAX_STRING_BYTES = 1_048_576;

    public const MAX_ARRAY_ELEMENTS = 65_536;

    /**
     * Runs a host operation. The only failure it expects is the Error of an append after the key
     * PHP_INT_MAX; anything else (a diagnostic, another throwable) is a bug of the operand rules,
     * refused as `host-unexpected` rather than trusted.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function host(callable $operation, string $subject): mixed
    {
        $diagnostic = null;
        set_error_handler(static function (int $level, string $message) use (&$diagnostic): bool {
            $diagnostic ??= $message;

            return true;
        });
        try {
            $result = $operation();
        } catch (InvariantViolation $violation) {
            throw $violation;
        } catch (Throwable $thrown) {
            if (str_contains($thrown->getMessage(), 'next element is already occupied')) {
                throw new ConstantRefusal(RefusalRule::NextElementOccupied, sprintf(
                    '%s adds an element without a key after the key PHP_INT_MAX, so PHP throws an Error: the next element is already occupied. Write the keys out.',
                    $subject,
                ));
            }
            throw self::unexpected($subject, $thrown->getMessage());
        } finally {
            restore_error_handler();
        }
        if ($diagnostic !== null) {
            throw self::unexpected($subject, $diagnostic);
        }

        return $result;
    }

    public static function unexpected(string $subject, string $message): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::HostUnexpected, sprintf(
            '%s could not be evaluated: PHP reported "%s". This is a bug of phpstan-contracts; please report it.',
            $subject,
            $message,
        ));
    }

    /**
     * One of int, float, string, bool, null, array, case.
     */
    public static function kind(mixed $value): string
    {
        return match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_string($value) => 'string',
            is_bool($value) => 'bool',
            $value === null => 'null',
            is_array($value) => 'array',
            default => 'case',
        };
    }

    public static function noun(mixed $value): string
    {
        return match (self::kind($value)) {
            'int' => 'an int',
            'float' => 'a float',
            'string' => 'a string',
            'bool' => 'a bool',
            'null' => 'null',
            'array' => 'an array',
            default => 'an enum case',
        };
    }

    public static function binary(string $op, mixed $a, mixed $b, string $subject): mixed
    {
        $ka = self::kind($a);
        $kb = self::kind($b);
        $numeric = static fn (string $kind): bool => $kind === 'int' || $kind === 'float';

        switch ($op) {
            case '+':
                if ($ka === 'array' && $kb === 'array') {
                    return self::sized(self::host(static fn (): array => $a + $b, $subject), $subject);
                }
                self::requireOperands($op, $a, $b, $numeric($ka) && $numeric($kb), 'ints and floats, or on two arrays', $subject);

                return self::host(static fn (): int|float => $a + $b, $subject);
            case '-':
            case '*':
                self::requireOperands($op, $a, $b, $numeric($ka) && $numeric($kb), 'ints and floats', $subject);

                return $op === '-'
                    ? self::host(static fn (): int|float => $a - $b, $subject)
                    : self::host(static fn (): int|float => $a * $b, $subject);
            case '/':
                self::requireOperands($op, $a, $b, $numeric($ka) && $numeric($kb), 'ints and floats', $subject);
                if ($b == 0) {
                    throw new ConstantRefusal(RefusalRule::DivisionByZero, sprintf('%s divides by zero, so PHP throws a DivisionByZeroError. Fix the divisor.', $subject));
                }

                return self::host(static fn (): int|float => $a / $b, $subject);
            case '%':
                self::requireInts($op, $a, $b, $subject);
                if ($b === 0) {
                    throw new ConstantRefusal(RefusalRule::DivisionByZero, sprintf('%s takes a modulo by zero, so PHP throws a DivisionByZeroError. Fix the divisor.', $subject));
                }

                return self::host(static fn (): int => $a % $b, $subject);
            case '**':
                self::requireOperands($op, $a, $b, $numeric($ka) && $numeric($kb), 'ints', $subject);
                if (($a == 0 && !is_nan((float) $a)) && $b < 0) {
                    throw new ConstantRefusal(RefusalRule::ZeroNegativePower, sprintf('%s raises zero to a negative power, which PHP 8.4 and later report as deprecated, running the error handler. Fix the base or the exponent.', $subject));
                }
                if (!is_int($a) || !is_int($b) || $b < 0) {
                    throw self::floatPower($subject);
                }
                $result = self::host(static fn (): int|float => $a ** $b, $subject);
                if (!is_int($result)) {
                    throw self::floatPower($subject);
                }

                return $result;
            case '&':
            case '|':
            case '^':
                self::requireInts($op, $a, $b, $subject);

                return match ($op) {
                    '&' => $a & $b,
                    '|' => $a | $b,
                    default => $a ^ $b,
                };
            case '<<':
            case '>>':
                self::requireInts($op, $a, $b, $subject);
                if ($b < 0) {
                    throw new ConstantRefusal(RefusalRule::NegativeShift, sprintf('%s shifts by a negative number, so PHP throws an ArithmeticError. Shift by 0 or more.', $subject));
                }

                return $op === '<<' ? self::host(static fn (): int => $a << $b, $subject) : self::host(static fn (): int => $a >> $b, $subject);
            case '.':
                foreach ([$a, $b] as $operand) {
                    if (is_float($operand)) {
                        throw new ConstantRefusal(RefusalRule::FloatToString, sprintf('%s converts a float to a string, whose digits depend on the precision ini setting, which is not modelled. Write the string as a literal.', $subject));
                    }
                }
                $scalar = static fn (string $kind): bool => in_array($kind, ['int', 'string', 'bool', 'null'], true);
                self::requireOperands($op, $a, $b, $scalar($ka) && $scalar($kb), 'ints, strings, bools and null', $subject);
                $result = self::host(static fn (): string => $a . $b, $subject);
                if (strlen($result) > self::MAX_STRING_BYTES) {
                    throw self::budget($subject, 'a string', self::MAX_STRING_BYTES . ' bytes');
                }

                return $result;
            case '===':
            case '!==':
                if (is_array($a) && is_array($b) && self::containsNan($a) && self::containsNan($b)) {
                    throw new ConstantRefusal(RefusalRule::NanArrayIdentity, sprintf(
                        '%s compares arrays that hold NAN with %s: PHP answers true when both are the same array in memory and compares the elements otherwise, which the extension does not model. Compare the elements instead, or keep NAN out of the arrays.',
                        $subject,
                        $op,
                    ));
                }
                $identical = self::identical($a, $b);

                return $op === '===' ? $identical : !$identical;
            case '==':
            case '!=':
            case '<>':
                self::requireComparable($op, $a, $b, $subject);
                $equal = self::host(static fn (): bool => $a == $b, $subject);

                return $op === '==' ? $equal : !$equal;
            case '<':
            case '<=':
            case '>':
            case '>=':
            case '<=>':
                self::requireComparable($op, $a, $b, $subject);
                if ((is_float($a) && is_string($b) && !is_numeric($b)) || (is_float($b) && is_string($a) && !is_numeric($a))) {
                    throw new ConstantRefusal(RefusalRule::FloatToString, sprintf('%s orders a float and a string that is not numeric, which converts the float to a string, whose digits depend on the precision ini setting, which is not modelled. Write the string as a literal.', $subject));
                }

                return self::host(static fn (): int|bool => match ($op) {
                    '<' => $a < $b,
                    '<=' => $a <= $b,
                    '>' => $a > $b,
                    '>=' => $a >= $b,
                    default => $a <=> $b,
                }, $subject);
            case 'xor':
                return self::truthy($a, $subject) xor self::truthy($b, $subject);
        }

        throw new ConstantRefusal(RefusalRule::OutsideGrammar, sprintf('%s uses the operator %s, which the extension cannot evaluate. Write the value as a literal, or with the operators listed in Class constants.', $subject, $op));
    }

    public static function unaryMinus(mixed $value, string $subject): int|float
    {
        if (!is_int($value) && !is_float($value)) {
            throw self::operandType('unary -', [$value], 'ints and floats', $subject);
        }

        return self::host(static fn (): int|float => -$value, $subject);
    }

    public static function unaryPlus(mixed $value, string $subject): int|float
    {
        if (!is_int($value) && !is_float($value)) {
            throw self::operandType('unary +', [$value], 'ints and floats', $subject);
        }
        if (is_float($value) && $value === 0.0 && fdiv(1, $value) < 0) {
            throw new ConstantRefusal(RefusalRule::UnaryPlusNegativeZero, sprintf('%s applies unary + to -0.0, which PHP evaluates to 0.0 or -0.0 depending on when the class is compiled. Write the value without the unary +.', $subject));
        }

        return $value;
    }

    public static function bitwiseNot(mixed $value, string $subject): int
    {
        if (is_float($value)) {
            throw self::floatToInt($subject);
        }
        if (!is_int($value)) {
            throw self::operandType('~', [$value], 'ints', $subject);
        }

        return ~$value;
    }

    /**
     * PHP's truthiness. An enum case is an object, so it is true; the host never receives it. PHP 8.5
     * warns when it converts NAN to a bool, which runs the error handler.
     */
    public static function truthy(mixed $value, string $subject): bool
    {
        if (is_float($value) && is_nan($value)) {
            throw new ConstantRefusal(RefusalRule::NanToBool, sprintf('%s converts NAN to a bool, which PHP 8.5 reports with a warning, running the error handler. Compare with is_nan() instead.', $subject));
        }

        return $value instanceof EnumCaseValue || (bool) $value;
    }

    /**
     * `===`: the same type, floats compared by value, arrays with the same keys in the same order and
     * identical values, cases of the same enum and name. The rule of {@see binary()} keeps out two arrays
     * that both hold NAN, where PHP's answer depends on whether they are the same array in memory.
     */
    public static function identical(mixed $a, mixed $b): bool
    {
        if ($a instanceof EnumCaseValue || $b instanceof EnumCaseValue) {
            return $a instanceof EnumCaseValue && $b instanceof EnumCaseValue && $a->is($b);
        }
        if (is_array($a) || is_array($b)) {
            if (!is_array($a) || !is_array($b) || count($a) !== count($b) || array_keys($a) !== array_keys($b)) {
                return false;
            }
            foreach ($a as $key => $value) {
                if (!self::identical($value, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    public static function containsNan(mixed $value): bool
    {
        if (is_float($value)) {
            return is_nan($value);
        }
        if (is_array($value)) {
            foreach ($value as $element) {
                if (self::containsNan($element)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * An array key or offset, as PHP normalises it. Only ints, strings and bools are accepted.
     */
    public static function key(mixed $key, string $subject, bool $offset = false): int|string
    {
        return match (true) {
            is_int($key), is_string($key) => $key,
            is_bool($key) => (int) $key,
            $key === null => throw new ConstantRefusal(RefusalRule::NullKey, sprintf("%s uses null as an array key, which PHP 8.5 reports as deprecated, running the error handler. Write the key as ''.", $subject)),
            is_float($key) => throw self::floatToInt($subject),
            is_array($key) => $offset
                ? throw new ConstantRefusal(RefusalRule::OperandType, sprintf('%s reads an array with an array as the key, which is not part of the verified subset. Use an int or a string key.', $subject))
                : throw new ConstantRefusal(RefusalRule::IllegalKeyArray, sprintf('%s uses an array as an array key: PHP stops with "Illegal offset type", for the whole file when it computes the key while compiling. Use an int or a string key.', $subject)),
            default => throw new ConstantRefusal(RefusalRule::IllegalKeyCase, sprintf('%s uses the enum case %s as an array key, so PHP throws a TypeError. Use ->value or ->name as the key.', $subject, $key instanceof EnumCaseValue ? $key->describe() : 'an object')),
        };
    }

    /**
     * @param array<int|string, mixed> $array
     * @return array<int|string, mixed>
     */
    public static function append(array $array, mixed $value, string $subject): array
    {
        return self::sized(self::host(static function () use ($array, $value): array {
            $array[] = $value;

            return $array;
        }, $subject), $subject);
    }

    /**
     * @param array<int|string, mixed> $array
     * @return array<int|string, mixed>
     */
    public static function set(array $array, int|string $key, mixed $value, string $subject): array
    {
        return self::sized(self::host(static function () use ($array, $key, $value): array {
            $array[$key] = $value;

            return $array;
        }, $subject), $subject);
    }

    /**
     * @param array<int|string, mixed> $array
     * @return array<int|string, mixed>
     */
    public static function sized(array $array, string $subject): array
    {
        if (count($array, COUNT_RECURSIVE) > self::MAX_ARRAY_ELEMENTS) {
            throw self::budget($subject, 'an array', self::MAX_ARRAY_ELEMENTS . ' elements');
        }

        return $array;
    }

    public static function budget(string $subject, string $what, string $limit): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::Budget, sprintf('%s builds a value larger than the extension evaluates (%s over %s). Split the table.', $subject, $what, $limit));
    }

    /**
     * The value PHP's lexer gives a float literal, from its source text: php-parser's own value differs
     * for hex, octal and binary literals over PHP_INT_MAX.
     */
    public static function floatLiteral(Float_ $node, string $subject): float
    {
        $raw = $node->getAttribute('rawValue');
        if (!is_string($raw)) {
            throw self::unexpected($subject, 'the float literal has no source text');
        }

        return self::floatFromSource($raw);
    }

    public static function floatFromSource(string $raw): float
    {
        $text = str_replace('_', '', $raw);
        $lower = strtolower($text);
        if (str_starts_with($lower, '0x')) {
            $value = 0.0;
            foreach (str_split(substr($lower, 2)) as $digit) {
                $value = $value * 16 + hexdec($digit);
            }

            return $value;
        }
        if (str_starts_with($lower, '0b')) {
            return self::digits(substr($lower, 2), 2);
        }
        if (str_starts_with($lower, '0o')) {
            return self::digits(substr($lower, 2), 8);
        }
        if (strlen($lower) > 1 && $lower[0] === '0' && strpbrk($lower, '.e') === false) {
            return self::digits(substr($lower, 1), 8);
        }

        return (float) $text;
    }

    /**
     * zend_oct_strtod() and zend_bin_strtod(): `v = v * base + c - '0'` in doubles, which rounds twice.
     */
    private static function digits(string $digits, int $base): float
    {
        $value = 0.0;
        foreach (str_split($digits) as $digit) {
            $value = ($value * $base + ord($digit)) - 48;
        }

        return $value;
    }

    /**
     * The first `\u{` escape that PHP rejects with a parse error in the raw text of a double-quoted
     * string, a heredoc or a backtick string: `\u{` not followed by hex digits and `}`. A backslash
     * consumes the next byte, so `\\u{zz}` is fine.
     */
    public static function invalidEscape(string $raw): ?string
    {
        $length = strlen($raw);
        for ($i = 0; $i < $length - 1; $i++) {
            if ($raw[$i] !== '\\') {
                continue;
            }
            if ($raw[$i + 1] === 'u' && ($raw[$i + 2] ?? '') === '{') {
                if (preg_match('/\G\\\\u\{[0-9a-fA-F]+\}/', $raw, $match, 0, $i) !== 1) {
                    $end = strpos($raw, '}', $i);

                    return $end === false ? substr($raw, $i, 4) : substr($raw, $i, $end - $i + 1);
                }
            }
            $i++;
        }

        return null;
    }

    /**
     * The first octal escape over `\377`, which PHP warns about when it compiles the file.
     */
    public static function octalOverflow(string $raw): ?string
    {
        $length = strlen($raw);
        for ($i = 0; $i < $length - 1; $i++) {
            if ($raw[$i] !== '\\') {
                continue;
            }
            if (preg_match('/\G\\\\([0-7]{1,3})/', $raw, $match, 0, $i) === 1 && octdec($match[1]) > 0o377) {
                return $match[0];
            }
            $i++;
        }

        return null;
    }

    public static function describe(mixed $value): string
    {
        if (is_float($value)) {
            $precision = ini_get('serialize_precision');
            ini_set('serialize_precision', '-1');
            try {
                return var_export($value, true);
            } finally {
                ini_set('serialize_precision', $precision === false ? '-1' : $precision);
            }
        }

        return match (true) {
            is_int($value) => (string) $value,
            is_string($value) => var_export($value, true),
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            $value instanceof EnumCaseValue => $value->describe(),
            default => 'an array',
        };
    }

    /**
     * A value written as PHP code, arrays included, for messages that show a whole table.
     */
    public static function export(mixed $value): string
    {
        if (!is_array($value)) {
            return self::describe($value);
        }
        $items = [];
        foreach ($value as $key => $element) {
            $items[] = (is_int($key) ? (string) $key : var_export($key, true)) . ' => ' . self::export($element);
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * A text that two values share exactly when PHP cannot tell them apart in the verified subset.
     */
    public static function canonical(mixed $value): string
    {
        return match (true) {
            is_int($value) => 'i:' . $value,
            is_float($value) => is_nan($value) ? 'd:nan' : 'd:' . bin2hex(pack('E', $value)),
            is_string($value) => 's:' . strlen($value) . ':' . base64_encode($value),
            is_bool($value) => 'b:' . (int) $value,
            $value === null => 'n',
            $value instanceof EnumCaseValue => 'e:' . strtolower(ltrim($value->enum, '\\')) . '::' . $value->case,
            is_array($value) => 'a:[' . implode(',', array_map(
                static fn (int|string $key, mixed $element): string => (is_int($key) ? 'i:' . $key : 's:' . strlen($key) . ':' . base64_encode($key)) . '=>' . self::canonical($element),
                array_keys($value),
                array_values($value),
            )) . ']',
            default => 'unknown',
        };
    }

    public static function floatToInt(string $subject): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::FloatToInt, sprintf('%s converts a float to an int implicitly (a float operand of %%, a bitwise operator or a shift, or a float array key or offset), which runs the error handler unless the float holds an integer in the range of int. Write an int.', $subject));
    }

    /**
     * @param list<mixed> $operands
     */
    public static function operandType(string $op, array $operands, string $allowed, string $subject): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::OperandType, sprintf(
            '%s applies %s to %s: in a constant, %s is only supported on %s. %s',
            $subject,
            $op,
            implode(' and ', array_map(self::noun(...), $operands)),
            $op,
            $allowed,
            $op === '.' ? 'Write the string.' : 'Write the number.',
        ));
    }

    private static function floatPower(string $subject): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::FloatPower, sprintf('%s raises to a power whose result is a float, which PHP computes with the C library of the machine it runs on, so it can differ in the last digit between platforms. Write the value as a literal.', $subject));
    }

    private static function requireOperands(string $op, mixed $a, mixed $b, bool $holds, string $allowed, string $subject): void
    {
        if (!$holds) {
            throw self::operandType($op, [$a, $b], $allowed, $subject);
        }
    }

    private static function requireInts(string $op, mixed $a, mixed $b, string $subject): void
    {
        if (is_float($a) || is_float($b)) {
            throw self::floatToInt($subject);
        }
        self::requireOperands($op, $a, $b, is_int($a) && is_int($b), 'ints', $subject);
    }

    private static function requireComparable(string $op, mixed $a, mixed $b, string $subject): void
    {
        foreach ([$a, $b] as $operand) {
            if (is_array($operand) || $operand instanceof EnumCaseValue) {
                throw new ConstantRefusal(RefusalRule::LooseCompare, sprintf(
                    '%s compares %s with %s, which is not part of the verified subset. Use ===, which compares keys, their order and values.',
                    $subject,
                    self::noun($operand),
                    $op,
                ));
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Solver;

use LogicException;
use PhpstanContracts\Smt\ShapeSort;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\Term;
use PhpstanContracts\Smt\UnionMember;
use PhpstanContracts\Smt\UnionSort;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Translate\ContainerWidening;
use PhpstanContracts\Translate\DomainBuilder;
use PhpstanContracts\Translate\Encoding;
use PhpstanContracts\Translate\PhpRound;
use PhpstanContracts\Translate\ListConcat;
use PhpstanContracts\Translate\StringFact;
use PhpstanContracts\Translate\UnionLift;
use PhpstanContracts\Translate\VarSpec;
use PhpstanContracts\Tests\Support\RequiresZ3;
use PhpstanContracts\Tests\Support\Z3Evaluator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The prover is only as good as its model of PHP. Each test here computes the
 * same operation in PHP and in Z3, through the terms the translator emits, and
 * requires the same answer, bit for bit.
 */
final class SemanticsTest extends TestCase
{
    use RequiresZ3;

    private Z3Evaluator $z3;

    protected function setUp(): void
    {
        $this->z3 = new Z3Evaluator($this->requireZ3());
    }

    /**
     * The laws of truncated division, proven for every pair of ints by
     * `IntegerFixture::divisionAndModuloObeyTheLawsOfTruncatedDivision`, leave out this one
     * pair: its quotient is not an int, and PHP throws.
     */
    public function testIntegerDivisionOfTheMinimumByMinusOneLeavesTheIntRange(): void
    {
        [$quotient] = $this->z3->evaluate([sprintf('(php_intdiv %s %s)', Smt::int(PHP_INT_MIN)->smt, Smt::int(-1)->smt)]);

        self::assertSame('9223372036854775808', Z3Evaluator::integer($quotient), 'PHP throws ArithmeticError here, which is the overflow obligation');
    }

    /**
     * PHP divides two ints as floats; within 2^53 the result, once rounded to an int, is the exact one.
     */
    public function testRoundedQuotientsAreThoseOfPhp(): void
    {
        $limit = 2 ** 53;
        $values = [0, 1, 2, 3, 7, 10, 99, 100, 2 ** 26 - 1, 2 ** 27 + 1, 2 ** 52 - 1, 2 ** 52 + 1, intdiv($limit, 3), intdiv($limit, 3) * 3 + 1, $limit - 2, $limit - 1, $limit];
        $values = array_values(array_unique([...$values, ...array_map(static fn (int $value): int => -$value, $values)]));

        $terms = [];
        $expected = [];
        foreach ($values as $a) {
            foreach ($values as $b) {
                if ($b === 0) {
                    continue;
                }
                $operands = Smt::int($a)->smt . ' ' . Smt::int($b)->smt;
                $terms[] = "(php_ceildiv $operands)";
                $expected[] = (string) (int) ceil($a / $b);
                $terms[] = "(php_floordiv $operands)";
                $expected[] = (string) (int) floor($a / $b);
                $terms[] = "(php_intdiv $operands)";
                $expected[] = (string) (int) ($a / $b);
            }
        }

        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
    }

    public function testTrimLeavesTheStringPhpLeavesAndNoOther(): void
    {
        $sets = [" \n\r\t\v\0", " \f\n\r\t\v\0", '/', 'ab', "\xff\""];
        $strings = ['', ' ', "  \n", 'a', ' a ', 'a b', " \0a b\v", "\fa\f", '/a//', '//', 'abcab', 'ba', "\xffx\"", "\xc2\xa0a", '\\a'];
        $constants = [];
        foreach (['b', 't', 'a'] as $name) {
            $constants[] = "(declare-const $name String)";
        }
        [$before, $trimmed, $after] = [Smt::symbol('b', Sort::string()), Smt::symbol('t', Sort::string()), Smt::symbol('a', Sort::string())];

        $formulas = [];
        foreach ($sets as $set) {
            foreach ($strings as $string) {
                $subject = Smt::stringLiteral($string);
                $php = trim($string, $set);
                $start = strlen($string) - strlen(ltrim($string, $set));
                $split = [Smt::stringLiteral(substr($string, 0, $start)), Smt::stringLiteral($php), Smt::stringLiteral(substr($string, $start + strlen($php)))];
                // What PHP leaves is a solution, and any solution is what PHP leaves.
                $formulas[] = Smt::isTrimmed($split[0], $split[1], $split[2], $set)->smt;
                $formulas[] = Smt::implies(
                    Smt::all(Smt::eq($subject, Smt::concat($before, Smt::concat($trimmed, $after))), Smt::isTrimmed($before, $trimmed, $after, $set)),
                    Smt::eq($trimmed, Smt::stringLiteral($php)),
                )->smt;
            }
        }

        self::assertSame(array_fill(0, count($formulas), true), $this->z3->holds($formulas, $constants));
    }

    public function testFloatArithmeticIsIeeeLikePhp(): void
    {
        $terms = [];
        $expected = [];
        foreach (self::floatPairs() as [$a, $b]) {
            $x = Smt::floatLiteral($a)->smt;
            $y = Smt::floatLiteral($b)->smt;

            $terms[] = "(fp.add RNE $x $y)";
            $expected[] = Z3Evaluator::phpFloatBits($a + $b);
            $terms[] = "(fp.sub RNE $x $y)";
            $expected[] = Z3Evaluator::phpFloatBits($a - $b);
            $terms[] = "(fp.mul RNE $x $y)";
            $expected[] = Z3Evaluator::phpFloatBits($a * $b);
            if ($b !== 0.0) {
                $terms[] = "(fp.div RNE $x $y)";
                $expected[] = Z3Evaluator::phpFloatBits($a / $b);
            }
        }

        $actual = array_map(Z3Evaluator::floatBits(...), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testFloatFunctionsAreIeeeLikePhp(): void
    {
        $terms = [];
        $expected = [];
        foreach (self::floatValues() as $a) {
            $x = Smt::floatLiteral($a)->smt;

            $terms[] = "(fp.neg $x)";
            $expected[] = Z3Evaluator::phpFloatBits(-$a);
            $terms[] = "(fp.abs $x)";
            $expected[] = Z3Evaluator::phpFloatBits(abs($a));
            $terms[] = "(fp.sqrt RNE $x)";
            $expected[] = Z3Evaluator::phpFloatBits(sqrt($a));
            $terms[] = "(fp.roundToIntegral RTN $x)";
            $expected[] = Z3Evaluator::phpFloatBits(floor($a));
            $terms[] = "(fp.roundToIntegral RTP $x)";
            $expected[] = Z3Evaluator::phpFloatBits(ceil($a));
        }

        $actual = array_map(Z3Evaluator::floatBits(...), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testFloatComparisonsAreIeeeLikePhp(): void
    {
        $terms = [];
        $expected = [];
        foreach (self::floatPairs() as [$a, $b]) {
            $x = Smt::floatLiteral($a)->smt;
            $y = Smt::floatLiteral($b)->smt;

            foreach ([['fp.lt', $a < $b], ['fp.leq', $a <= $b], ['fp.gt', $a > $b], ['fp.geq', $a >= $b], ['fp.eq', $a === $b]] as [$function, $result]) {
                $terms[] = "($function $x $y)";
                $expected[] = $result ? 'true' : 'false';
            }
        }

        $actual = array_map(static fn (string|array $value): string => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testNanAndSignedZeroEqualityDifferFromStructuralEquality(): void
    {
        $nan = Smt::floatLiteral(NAN)->smt;
        $zero = Smt::floatLiteral(0.0)->smt;
        $negativeZero = Smt::floatLiteral(-0.0)->smt;

        [$nanIsNan, $nanStructural, $zerosIeee, $zerosStructural] = $this->z3->evaluate([
            "(fp.eq $nan $nan)",
            "(= $nan $nan)",
            "(fp.eq $zero $negativeZero)",
            "(= $zero $negativeZero)",
        ]);

        self::assertSame('false', $nanIsNan, 'NAN === NAN is false in PHP');
        self::assertSame('true', $nanStructural, 'which is why the translator never uses = for ===');
        self::assertSame('true', $zerosIeee, '0.0 === -0.0 is true in PHP');
        self::assertSame('false', $zerosStructural);
    }

    public function testIntToFloatConversionRoundsToNearestEvenLikePhp(): void
    {
        $values = [0, 1, -1, 9007199254740993, -9007199254740993, 9007199254740995, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX - 1];
        mt_srand(11);
        for ($i = 0; $i < 200; ++$i) {
            $values[] = mt_rand(0, 3) === 0 ? mt_rand(PHP_INT_MIN, PHP_INT_MAX) : mt_rand(-1000000, 1000000);
        }

        $terms = array_map(static fn (int $v): string => Smt::intToFloat(Smt::int($v))->smt, $values);
        $expected = array_map(static fn (int $v): string => Z3Evaluator::phpFloatBits((float) $v), $values);

        $actual = array_map(Z3Evaluator::floatBits(...), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testIntToStringIsTheDecimalFormLikePhp(): void
    {
        $values = [0, 1, -1, 9, 10, -10, 99, 100, 1000000, -1000000, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX - 1, PHP_INT_MIN + 1];
        mt_srand(17);
        for ($i = 0; $i < 200; ++$i) {
            $values[] = mt_rand(0, 3) === 0 ? mt_rand(PHP_INT_MIN, PHP_INT_MAX) : mt_rand(-100000, 100000);
        }

        $terms = array_map(
            static fn (int $v): string => sprintf('(= (php_int_to_string %s) %s)', Smt::int($v)->smt, Smt::stringLiteral((string) $v)->smt),
            $values,
        );
        $expected = array_fill(0, count($values), 'true');
        $actual = array_map(static fn (string|array $value): string => Z3Evaluator::integer($value), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testIntPlusFloatConvertsTheIntFirstLikePhp(): void
    {
        $terms = [];
        $expected = [];
        foreach ([[9007199254740993, 0.0], [PHP_INT_MAX, 1.0], [-5, 0.5], [3, -0.0]] as [$int, $float]) {
            $terms[] = sprintf('(fp.add RNE %s %s)', Smt::intToFloat(Smt::int($int))->smt, Smt::floatLiteral($float)->smt);
            $expected[] = Z3Evaluator::phpFloatBits($int + $float);
        }

        $actual = array_map(Z3Evaluator::floatBits(...), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testFloatToIntTruncatesTowardZeroLikePhp(): void
    {
        $values = [0.0, -0.0, 0.5, -0.5, 1.5, -1.5, 2.5, 19.99 * 100.0, 1e15, -1e15, 9.2e18, -9.2e18, 123456789.987, -123456789.987, 4503599627370497.0];
        mt_srand(13);
        for ($i = 0; $i < 150; ++$i) {
            $values[] = (mt_rand() / mt_getrandmax() - 0.5) * 10 ** mt_rand(0, 18);
        }

        $terms = array_map(static fn (float $v): string => Smt::floatToInt(Smt::floatLiteral($v))->smt, $values);
        $expected = array_map(static fn (float $v): string => (string) (int) $v, $values);

        $actual = array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testEveryByteIsOneCharacterWithTheSameCode(): void
    {
        $terms = [];
        for ($byte = 0; $byte < 256; ++$byte) {
            $terms[] = sprintf('(str.to_code %s)', Smt::stringLiteral(chr($byte))->smt);
            $terms[] = sprintf('(str.len %s)', Smt::stringLiteral(chr($byte))->smt);
        }

        $actual = array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms));

        $expected = [];
        for ($byte = 0; $byte < 256; ++$byte) {
            $expected[] = (string) $byte;
            $expected[] = '1';
        }

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testStringFunctionsCountBytesLikePhp(): void
    {
        $strings = ['', 'a', 'abc', 'abcabc', 'xx', 'xxx', "caf\xc3\xa9", "\x00\x01", 'a"b', 'a\\b', 'STAFF-ABC123', '.jpg', 'shell.png.php', '€', "\xff\xfe"];

        $terms = [];
        $expected = [];
        foreach ($strings as $haystack) {
            $h = Smt::stringLiteral($haystack)->smt;
            $terms[] = "(str.len $h)";
            $expected[] = (string) strlen($haystack);

            foreach ($strings as $needle) {
                $n = Smt::stringLiteral($needle)->smt;
                $terms[] = "(str.prefixof $n $h)";
                $expected[] = str_starts_with($haystack, $needle) ? 'true' : 'false';
                $terms[] = "(str.suffixof $n $h)";
                $expected[] = str_ends_with($haystack, $needle) ? 'true' : 'false';
                $terms[] = "(str.contains $h $n)";
                $expected[] = str_contains($haystack, $needle) ? 'true' : 'false';
                $terms[] = "(str.len (str.++ $h $n))";
                $expected[] = (string) strlen($haystack . $needle);
                $terms[] = "(= $h $n)";
                $expected[] = $haystack === $needle ? 'true' : 'false';
            }
        }

        $actual = array_map(static fn (string|array $value): string => Z3Evaluator::integer($value), $this->z3->evaluate($terms));

        $this->assertSameResults($terms, $expected, $actual);
    }

    public function testIntLikeStringsAreTheDecimalFormOfAnIntLikePhp(): void
    {
        $strings = [...self::stringCorpus(), '9223372036854775807', '9223372036854775808', '-9223372036854775808', '-9223372036854775809', '-0', '01', '+1', ' 1', '1 ', '0', '', '-', '00', "1\0", '99999999999999999999'];

        $terms = [];
        $expected = [];
        foreach ($strings as $string) {
            $terms[] = Smt::isIntLike(Smt::stringLiteral($string))->smt;
            $expected[] = (string) (int) $string === $string ? 'true' : 'false';
        }

        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
    }

    public function testIntLikeStringsAroundTheInt64BoundariesAreTheArrayKeyConversionOfPhp(): void
    {
        // Every string that differs from a boundary by one digit, for both signs, and the lengths around it.
        $strings = [];
        foreach (['9223372036854775807', '9223372036854775808'] as $boundary) {
            for ($position = 0; $position < strlen($boundary); ++$position) {
                for ($digit = 0; $digit <= 9; ++$digit) {
                    $variant = substr($boundary, 0, $position) . $digit . substr($boundary, $position + 1);
                    $strings[] = $variant;
                    $strings[] = '-' . $variant;
                }
            }
            $strings[] = substr($boundary, 1);
            $strings[] = '-' . substr($boundary, 1);
            $strings[] = $boundary . '0';
            $strings[] = '-' . $boundary . '0';
            $strings[] = '0' . $boundary;
            $strings[] = '-0' . $boundary;
        }

        $terms = [];
        $expected = [];
        foreach (array_values(array_unique($strings)) as $string) {
            $terms[] = Smt::isIntLike(Smt::stringLiteral($string))->smt;
            $expected[] = self::isAnIntKey([$string => 1]) ? 'true' : 'false';
        }

        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
    }

    /**
     * The key PHP stores for a key: an int for the strings that are the decimal form of an int.
     */
    private static function phpKey(int|string $key): int|string
    {
        return array_key_first([$key => 1]);
    }

    /**
     * @param array<array-key, int> $array
     */
    private static function isAnIntKey(array $array): bool
    {
        return is_int(array_key_first($array));
    }

    /**
     * A map reads a PHP key as a string: an int `n` is `php_int_to_string(n)`, a string is itself. That is
     * a bijection between PHP keys and strings exactly when two keys are the same PHP key iff their model
     * strings are equal, and an int key never has a model string that a string key could also have. PHP
     * decides the left side of both with `array_key_first([$key => 1])`.
     */
    public function testTheModelStringOfAPhpKeyIsOneToOneLikePhp(): void
    {
        $ints = [0, 1, -1, 9, 10, -10, 42, 100, 255, -255, 1000000, 4611686018427387904, PHP_INT_MAX - 1, PHP_INT_MAX, PHP_INT_MIN + 1, PHP_INT_MIN];
        $strings = [...self::stringCorpus(), '9223372036854775807', '9223372036854775808', '-9223372036854775808', '-9223372036854775809', '-0', '01', '+1', ' 1', '1 ', '0', '', '-', '00', "1\0", '1.0', '1e3', '99999999999999999999', '10', '-10', '42', '255', '-255', '1000000'];

        // An int key is a string that PHP would turn back into the same int key.
        $terms = [];
        $expected = [];
        foreach ($ints as $int) {
            $terms[] = Smt::isIntLike(Smt::call('php_int_to_string', Sort::string(), Smt::int($int)))->smt;
            $expected[] = self::phpKey((string) $int) === $int ? 'true' : 'false';
        }
        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
        self::assertSame(array_fill(0, count($ints), 'true'), $expected);

        // An int key and a string key are the same PHP key iff their model strings are equal.
        $terms = [];
        $expected = [];
        foreach ($ints as $int) {
            foreach ($strings as $string) {
                $terms[] = Smt::eq(Smt::call('php_int_to_string', Sort::string(), Smt::int($int)), Smt::stringLiteral($string))->smt;
                $expected[] = self::phpKey($int) === self::phpKey($string) ? 'true' : 'false';
            }
        }
        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
        self::assertContains('true', $expected, 'the corpus holds string keys that PHP turns into the int keys');

        // The model string of a string key that PHP turns into an int is the decimal form of that int.
        $terms = [];
        $expected = [];
        foreach ($strings as $string) {
            $key = self::phpKey($string);
            if (is_int($key)) {
                $terms[] = Smt::call('php_int_to_string', Sort::string(), Smt::int($key))->smt;
                $expected[] = Smt::stringLiteral($string)->smt;
            }
        }
        $this->assertSameResults($terms, $expected, array_map(static fn (string|array $value): string => is_string($value) ? $value : '?', $this->z3->evaluate($terms)));
        self::assertNotSame([], $terms);
    }

    public function testNumericStringsAreWhatIsNumericAcceptsLikePhp(): void
    {
        $strings = [...self::stringCorpus(), '0x1A', '0b101', '1_000', "1\xA0", "\xA01", '1e', '1e+', '.e1', '5.', '.5', '1e5', ' 1e5 ', '-.5e-3', 'INF', 'NAN', '1e999', str_repeat('9', 400), "12\0", ' ', '', '+', '-', '.', '+.5', '--1', '1..2', "\t1\n", "1\v", "\f1", "\xD9\xA0", "\xEF\xBC\x91", "1\xD9\xA0"];

        $terms = [];
        $expected = [];
        foreach ($strings as $string) {
            $terms[] = Smt::isNumericString(Smt::stringLiteral($string))->smt;
            $expected[] = is_numeric($string) ? 'true' : 'false';
        }

        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
    }

    public function testAccessoryStringFactsMatchPhpStansDefinitions(): void
    {
        $strings = [...self::stringCorpus(), 'abc', 'ABC', 'Abc', 'a1-', 'A1-', "caf\xC3\xA9", "CAF\xC3\x89", "\xE9", "\xC9", '[', '`', '@', '{', '0', '00', ' ', "\0"];
        for ($byte = 0; $byte < 256; ++$byte) {
            $strings[] = chr($byte);
        }

        $terms = [];
        $expected = [];
        foreach ($strings as $string) {
            $term = Smt::stringLiteral($string);
            $terms[] = StringFact::Lowercase->holds($term)->smt;
            $expected[] = strtolower($string) === $string ? 'true' : 'false';
            $terms[] = StringFact::Uppercase->holds($term)->smt;
            $expected[] = strtoupper($string) === $string ? 'true' : 'false';
            $terms[] = StringFact::NonFalsy->holds($term)->smt;
            $expected[] = !in_array($string, ['', '0'], true) ? 'true' : 'false';
            $terms[] = StringFact::DecimalInt->holds($term)->smt;
            $expected[] = (string) (int) $string === $string ? 'true' : 'false';
            $terms[] = StringFact::NonDecimalInt->holds($term)->smt;
            $expected[] = (string) (int) $string !== $string ? 'true' : 'false';
            $terms[] = StringFact::Numeric->holds($term)->smt;
            $expected[] = is_numeric($string) ? 'true' : 'false';
        }

        $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::integer(...), $this->z3->evaluate($terms)));
    }

    /**
     * Every string of up to three bytes over an alphabet of the bytes that matter to numbers and case,
     * and 3000 random strings of up to 12 bytes over it.
     *
     * @return list<string>
     */
    private static function stringCorpus(): array
    {
        $alphabet = ['0', '1', '9', '.', 'e', 'E', '+', '-', ' ', "\t", "\n", "\r", "\x0B", "\x0C", 'x', "\0", "\xA0", 'a', 'Z'];
        $corpus = [''];
        foreach ($alphabet as $a) {
            $corpus[] = $a;
            foreach ($alphabet as $b) {
                $corpus[] = $a . $b;
                foreach ($alphabet as $c) {
                    $corpus[] = $a . $b . $c;
                }
            }
        }

        mt_srand(7);
        for ($n = 0; $n < 3000; ++$n) {
            $string = '';
            for ($length = mt_rand(4, 12); $length > 0; --$length) {
                $string .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }
            $corpus[] = $string;
        }

        return $corpus;
    }

    /**
     * round() is the _php_math_round() of php-src 8.3, 8.4 and 8.5, in its three algorithms. The references below
     * follow the C code; they are checked against the round() of the PHP that runs the test, for the algorithm of
     * its version, and the terms of {@see PhpRound} are checked against them for every algorithm.
     */
    public function testRoundIsTheRoundOfPhp83To85(): void
    {
        $values = [
            ...self::floatValues(),
            0.285, 1.005, 2.675, 9.995, 5.055, 1.955, 1234.5678, -0.3, 0.3, -2.5, 2.5, 1.4999999999999998, 0.49999999999999994,
            -0.49999999999999994, 4503599627370497.0, 4503599627370498.0, -4503599627370498.0, 1e15 + 0.5, 1e14 + 0.5, 1e16, 12.345, -12.345,
            1e-9, -1e-9, 3e-8, 1e-8, 9.999999999999999e-9, 1e22, 1.0000000000000002e22, 9.999999999999998e21, 0.045, 1.0000000000000002,
        ];
        for ($exponent = -8; $exponent <= 22; ++$exponent) {
            $power = (float) ('1e' . $exponent);
            array_push($values, $power, -$power, $power * (1 + PHP_FLOAT_EPSILON), $power * (1 - PHP_FLOAT_EPSILON / 2), $power * 2.5);
        }
        $places = [0, 1, 2, 3, 7, 8, PhpRound::MAX_PLACES];
        $algorithms = [PhpRound::PHP83 => PhpRound::MAX_PLACES_83, PhpRound::PHP84 => PhpRound::MAX_PLACES, PhpRound::PHP84_FIXED => PhpRound::MAX_PLACES];

        $running = PhpRound::algorithms(PHP_VERSION_ID, PHP_VERSION_ID);
        if ($running !== null) {
            foreach ($values as $value) {
                foreach ($places as $place) {
                    if ($running[0] === PhpRound::PHP83 && $place > PhpRound::MAX_PLACES_83 && abs($value) < 1e-8) {
                        continue;
                    }
                    self::assertSame(Z3Evaluator::phpFloatBits(round($value, $place)), Z3Evaluator::phpFloatBits(self::referenceRound($running[0], $value, $place)), sprintf('round(%s, %d)', var_export($value, true), $place));
                }
            }
        }
        self::assertNotSame(self::referenceRound(PhpRound::PHP84_FIXED, 4503599627370498.0, 0), self::referenceRound(PhpRound::PHP84, 4503599627370498.0, 0), 'the two algorithms of 8.4 differ on a large integral value');
        self::assertNotSame(self::referenceRound(PhpRound::PHP83, 0.285, 2), self::referenceRound(PhpRound::PHP84, 0.285, 2) + 1.0, 'the reference of 8.3 runs');

        $cases = [];
        foreach ($algorithms as $algorithm => $highest) {
            foreach ($values as $value) {
                foreach ($places as $place) {
                    if ($place <= $highest) {
                        $cases[] = [$algorithm, $value, $place];
                    }
                }
            }
        }

        // The terms of 8.3 are long: they are built and evaluated a few at a time, to stay within memory.
        foreach (array_chunk($cases, 100) as $chunk) {
            $terms = array_map(static fn (array $case): string => PhpRound::term($case[0], Smt::floatLiteral($case[1]), $case[2])->smt, $chunk);
            $expected = array_map(static fn (array $case): string => Z3Evaluator::phpFloatBits(self::referenceRound($case[0], $case[1], $case[2])), $chunk);
            $this->assertSameResults($terms, $expected, array_map(Z3Evaluator::floatBits(...), $this->z3->evaluate($terms)));
        }
    }

    /**
     * The bounds that the translation asserts next to round() with a precision of 0 are a theorem of the algorithms
     * they are stated for, over every float: asserting them changes no answer.
     */
    public function testTheBoundsOfRoundAreATheorem(): void
    {
        $value = Smt::symbol('v', Sort::float());
        // A set of algorithms states the bound of each, under the weakest condition among them: these two imply the others.
        foreach ([PhpRound::PHP84, PhpRound::PHP84_FIXED] as $algorithm) {
            $bounds = PhpRound::bounds($value, PhpRound::term($algorithm, $value, 0), 0, [$algorithm]);
            self::assertNotNull($bounds);
            self::assertSame('unsat', $this->check($bounds), sprintf('the bounds of algorithm %d', $algorithm));
        }
        self::assertNull(PhpRound::bounds($value, $value, 0, [PhpRound::PHP83, PhpRound::PHP84]), 'no bound is stated for the algorithm of 8.3');
        self::assertNull(PhpRound::bounds($value, $value, 2, [PhpRound::PHP84]), 'nor for a precision above 0');

        // Without the limit of 2^52, the algorithm before #22461 breaks them: round(2^52 + 2) is 2^52 + 4.
        $rounded = PhpRound::term(PhpRound::PHP84, $value, 0);
        $unbounded = Smt::any(Smt::fpIs('fp.isNaN', $value), Smt::all(
            Smt::fpCompare('fp.leq', Smt::fpRound('RTN', $value), $rounded),
            Smt::fpCompare('fp.leq', $rounded, Smt::fpRound('RTP', $value)),
        ));
        self::assertSame('sat', $this->check($unbounded));
    }

    /**
     * Whether the negation of a formula over the float `v` is satisfiable, in a script of its own: Z3's incremental
     * solver, which the evaluator uses, does not settle these formulas within minutes, its default one in seconds.
     */
    private function check(Term $formula): string
    {
        $script = tempnam(sys_get_temp_dir(), 'round') ?: throw new LogicException('No temporary file.');
        file_put_contents($script, "(declare-const v (_ FloatingPoint 11 53))\n(assert (not " . $formula->smt . "))\n(check-sat)\n");
        try {
            $process = new Process([$this->requireZ3(), '-T:300', $script]);
            $process->setTimeout(330);
            $process->run();

            return trim($process->getOutput());
        } finally {
            unlink($script);
        }
    }

    /**
     * Each PHP version picks one algorithm, up to the versions that are not released.
     */
    public function testRoundAlgorithmsByPhpVersion(): void
    {
        self::assertSame([PhpRound::PHP83], PhpRound::algorithms(80300, 80399));
        self::assertSame([PhpRound::PHP84, PhpRound::PHP84_FIXED], PhpRound::algorithms(80400, 80499));
        self::assertSame([PhpRound::PHP84], PhpRound::algorithms(80400, 80425));
        self::assertSame([PhpRound::PHP84_FIXED], PhpRound::algorithms(80426, 80499));
        self::assertSame([PhpRound::PHP84_FIXED], PhpRound::algorithms(80511, 80599));
        self::assertSame([PhpRound::PHP84, PhpRound::PHP84_FIXED], PhpRound::algorithms(80426, 80599), '8.5.0 to 8.5.10 come before the fix');
        self::assertSame([PhpRound::PHP84, PhpRound::PHP84_FIXED], PhpRound::algorithms(80426, 80510));
        self::assertSame([PhpRound::PHP83, PhpRound::PHP84, PhpRound::PHP84_FIXED], PhpRound::algorithms(80300, 80599));
        self::assertNull(PhpRound::algorithms(80300, 89999));
        self::assertNull(PhpRound::algorithms(80200, 80399));
        self::assertNull(PhpRound::algorithms(null, 80399));
    }

    /**
     * _php_math_round(value, places, PHP_ROUND_HALF_UP) of ext/standard/math.c, as each algorithm computes it.
     */
    private static function referenceRound(int $algorithm, float $value, int $places): float
    {
        return $algorithm === PhpRound::PHP83 ? self::referenceRound83($value, $places) : self::referenceRound84($value, $places, $algorithm === PhpRound::PHP84_FIXED);
    }

    /**
     * php-src 8.3: php_intlog10abs() is a binary search in the powers of ten from 1e-8 to 1e22, and calls log10() outside.
     */
    private static function referenceRound83(float $value, int $places): float
    {
        $power = static fn (int $exponent): float => (float) ('1e' . $exponent);
        $helper = static fn (float $x): float => $x >= 0.0 ? floor($x + 0.5) : ceil($x - 0.5);
        if (!is_finite($value) || $value == 0.0) {
            return $value;
        }
        $absolute = abs($value);
        if ($absolute < 1e-8 || $absolute > 1e22) {
            $log = (int) floor(log10($absolute));
        } else {
            $table = array_map($power, range(-8, 22));
            $log = 15;
            foreach ([8, 4, 2, 1] as $step) {
                $log += $absolute < $table[$log] ? -$step : $step;
            }
            if ($absolute < $table[$log]) {
                --$log;
            }
            $log -= 8;
        }
        $precisionPlaces = 14 - $log;
        $f1 = $power($places);
        if ($precisionPlaces > $places && $precisionPlaces - 15 < $places) {
            $f2 = $precisionPlaces <= 22 ? $power($precisionPlaces) : 10.0 ** $precisionPlaces;
            $tmp = $helper($value * $f2) / $power($precisionPlaces - $places);
        } else {
            $tmp = $value * $f1;
            if (abs($tmp) >= 1e15) {
                return $value;
            }
        }
        $tmp = $helper($tmp);

        return $places > 0 ? $tmp / $f1 : $tmp * $f1;
    }

    /**
     * php-src 8.4 and 8.5, with or without the early return of #22461.
     */
    private static function referenceRound84(float $value, int $places, bool $keepsIntegral): float
    {        $negative = static function (float $x): bool {
            $bits = unpack('J', pack('E', $x));

            return is_array($bits) && (((int) $bits[1]) & PHP_INT_MIN) !== 0;
        };
        $copysign = static fn (float $magnitude, float $sign): float => $negative($sign) ? -$magnitude : $magnitude;

        if (!is_finite($value) || $value == 0.0) {
            return $value;
        }
        if ($keepsIntegral && $places === 0 && $value == ($value < 0.0 ? ceil($value) : floor($value))) {
            return $value;
        }
        $exponent = (float) (10 ** $places);
        if ($value >= 0.0) {
            $tmp = floor($places > 0 ? $value * $exponent : $value / $exponent);
            $tmp2 = $tmp + 1.0;
        } else {
            $tmp = ceil($places > 0 ? $value * $exponent : $value / $exponent);
            $tmp2 = $tmp - 1.0;
        }
        if (($places > 0 ? $tmp2 / $exponent : $tmp2 * $exponent) == $value) {
            $tmp = $tmp2;
        }
        if (abs($tmp) >= 1e16) {
            return $value;
        }
        $edge = $places > 0 ? abs(($tmp + $copysign(0.5, $tmp)) / $exponent) : abs(($tmp + $copysign(0.5, $tmp)) * $exponent);
        if (abs($value) >= $edge) {
            $tmp += $copysign(1.0, $tmp);
        }

        return $places > 0 ? $tmp / $exponent : $tmp * $exponent;
    }

    /**
     * @return list<float>
     */
    private static function floatValues(): array
    {
        $values = [
            0.0, -0.0, 1.0, -1.0, 0.1, 0.2, 0.3, 0.5, 1.5, 2.5, -0.5, -1.5, -2.5, 19.99, 100.0,
            1e308, -1e308, 5e-324, 2.2250738585072014e-308, PHP_FLOAT_MAX, -PHP_FLOAT_MAX, PHP_FLOAT_EPSILON,
            9007199254740993.0, 4503599627370496.5, 123456789.123456789, INF, -INF, NAN,
        ];

        mt_srand(42);
        for ($i = 0; $i < 120; ++$i) {
            $bits = (mt_rand(0, 0x7FFFFFFF) << 32) | mt_rand(0, 0xFFFFFFFF);
            if (mt_rand(0, 1) === 1) {
                $bits |= PHP_INT_MIN;
            }
            $unpacked = unpack('E', pack('J', $bits));
            $values[] = is_array($unpacked) && !is_nan($unpacked[1]) ? $unpacked[1] : 1.0;
        }

        return $values;
    }

    /**
     * @return list<array{float, float}>
     */
    private static function floatPairs(): array
    {
        $values = self::floatValues();
        $pairs = [];
        foreach (array_slice($values, 0, 28) as $a) {
            foreach (array_slice($values, 0, 28) as $b) {
                $pairs[] = [$a, $b];
            }
        }
        for ($i = 28; $i + 1 < count($values); $i += 2) {
            $pairs[] = [$values[$i], $values[$i + 1]];
        }

        return $pairs;
    }

    /**
     * A shape is built with its fields in the canonical order of its sort, whatever order the
     * literal is written in, and `$shape['key']` is the accessor of that key: PHP reads the
     * value that was stored under the key.
     */
    public function testShapeFieldReadsReturnTheValueOfThatKeyLikePhp(): void
    {
        $fieldSorts = [
            'net' => Sort::int(),
            'label' => Sort::string(),
            'ratio' => Sort::float(),
            'note' => Sort::nullable(Sort::string()),
            'ok' => Sort::bool(),
        ];
        $sort = Sort::shape(ShapeSort::of($fieldSorts), array_keys($fieldSorts));
        $arrays = [
            ['ratio' => -0.0, 'note' => null, 'ok' => true, 'net' => PHP_INT_MIN, 'label' => "a\0\xC3\xA9"],
            ['note' => 'x', 'label' => '', 'net' => PHP_INT_MAX, 'ratio' => NAN, 'ok' => false],
            ['net' => 0, 'label' => 'EUR', 'ratio' => INF, 'note' => '', 'ok' => true],
        ];

        $encoding = new Encoding();
        $encoding->registerSort($sort);
        $terms = [];
        $expected = [];
        foreach ($arrays as $index => $array) {
            $other = $arrays[($index + 1) % count($arrays)];
            // An ite hides the components of the literal, so the read goes through the accessor of the datatype.
            $selected = new Term(
                sprintf('(ite (= 1 1) %s %s)', $this->shapeLiteral($sort, $array)->smt, $this->shapeLiteral($sort, $other)->smt),
                $sort,
            );
            foreach ($array as $key => $value) {
                $terms[] = sprintf('(= %s %s)', Smt::shapeField($selected, $key)->smt, $this->valueTerm($fieldSorts[$key], $value)->smt);
                $expected[] = 'true';
            }
            // The value stored under another key is another value.
            $terms[] = sprintf('(= %s %s)', Smt::shapeField($selected, 'net')->smt, $this->valueTerm(Sort::int(), $other['net'])->smt);
            $expected[] = 'false';
        }

        $actual = array_map(
            static fn (string|array $value): string => is_string($value) ? $value : 'not a bool',
            $this->z3->evaluate($terms, (new ScriptRenderer())->declarations($encoding)),
        );
        $this->assertSameResults($terms, $expected, $actual);
    }

    /**
     * `count()`, `$list[$k]`, `$list[] = $x` (and the copy it leaves alone), `isset($list[$i])` and
     * `$list[$i] ?? $default` against real PHP arrays, for ints at both ends, strings with NUL and
     * non-ASCII bytes, floats with NAN, both zeros and infinities, bools and nullable ints whose
     * `null` elements make `isset()` false. A list built from a literal has junk beyond its length,
     * so every formula must hold for any contents of that junk.
     */
    public function testListOperationsMatchPhpArrays(): void
    {
        $pools = [
            'int' => [Sort::int(), [PHP_INT_MIN, PHP_INT_MAX, -1, 0, 1, 42]],
            'string' => [Sort::string(), ['', "a\0b", "\xC3\xA9", 'EUR', "\xFF", '0']],
            'float' => [Sort::float(), [0.0, -0.0, NAN, INF, -INF, 1.5, PHP_FLOAT_MAX]],
            'bool' => [Sort::bool(), [true, false]],
            'nullable int' => [Sort::nullable(Sort::int()), [null, 0, PHP_INT_MAX, -5]],
        ];

        mt_srand(11);
        $formulas = [];
        foreach ($pools as $name => [$elementSort, $pool]) {
            $listSort = Sort::list($elementSort);
            $encoding = new Encoding();
            $encoding->registerSort($listSort);
            $declarations = [...(new ScriptRenderer())->declarations($encoding), sprintf('(declare-const base %s)', $listSort->smt)];
            $base = Smt::symbol('base', $listSort);
            $default = $pool[array_key_last($pool)];
            $defaultTerm = $this->valueTerm($elementSort->isNullable() ? ($elementSort->inner ?? $elementSort) : $elementSort, $elementSort->isNullable() ? 7 : $default);

            $lists = [[], array_slice($pool, 0, 1), array_slice($pool, 0, 2)];
            for ($i = 0; $i < 8; ++$i) {
                $length = mt_rand(0, 6);
                $list = [];
                for ($k = 0; $k < $length; ++$k) {
                    $list[] = $pool[mt_rand(0, count($pool) - 1)];
                }
                $lists[] = $list;
            }
            $long = [];
            for ($k = 0; $k < 12; ++$k) {
                $long[] = $pool[mt_rand(0, count($pool) - 1)];
            }
            $lists[] = $long;


            foreach ($lists as $php) {
                $term = Smt::listLiteral($listSort, array_map(fn (mixed $value): Term => $this->valueTerm($elementSort, $value), $php), $base);
                $length = count($php);
                $claims = [sprintf('(= %s %d)', Smt::listLength($term)->smt, $length)];

                foreach ($php as $key => $value) {
                    $claims[] = sprintf('(= %s %s)', Smt::listItem($term, Smt::int($key))->smt, $this->valueTerm($elementSort, $value)->smt);
                }

                // `$copy = $list; $copy[] = $x;` leaves `$list` alone.
                $x = $pool[mt_rand(0, count($pool) - 1)];
                $copy = $php;
                $copy[] = $x;
                $appended = Smt::listAppend($term, $this->valueTerm($elementSort, $x));
                $claims[] = sprintf('(= %s %d)', Smt::listLength($appended)->smt, count($copy));
                foreach ($copy as $key => $value) {
                    $claims[] = sprintf('(= %s %s)', Smt::listItem($appended, Smt::int($key))->smt, $this->valueTerm($elementSort, $value)->smt);
                }

                foreach (range(-2, $length + 1) as $index) {
                    $at = Smt::int($index);
                    $element = Smt::listItem($term, $at);
                    $present = $elementSort->isNullable()
                        ? Smt::all(Smt::hasKey($term, $at), Smt::not(Smt::isNone($element)))
                        : Smt::hasKey($term, $at);
                    $claims[] = Smt::eq($present, Smt::bool(isset($php[$index])))->smt;

                    $value = $elementSort->isNullable() ? Smt::unwrap($element) : $element;
                    $coalesced = Smt::ite($present, $value, $defaultTerm);
                    $expected = $php[$index] ?? ($elementSort->isNullable() ? 7 : $default);
                    $claims[] = Smt::eq($coalesced, $this->valueTerm($elementSort->isNullable() ? Sort::int() : $elementSort, $expected))->smt;
                }

                foreach ($claims as $claim) {
                    $formulas[$name][] = [$claim, $declarations];
                }
            }
        }

        foreach ($formulas as $name => $claims) {
            $declarations = $claims[0][1];
            $texts = array_map(static fn (array $claim): string => $claim[0], $claims);
            $failed = [];
            foreach ($this->z3->holds($texts, $declarations) as $position => $holds) {
                if (!$holds) {
                    $failed[] = $texts[$position];
                }
            }
            self::assertSame([], array_slice($failed, 0, 5), sprintf('%d of %d claims about lists of %s differ from PHP.', count($failed), count($texts), $name));
        }
    }

    /**
     * `[...$a, ...$b]`, `[...$a, $x]` and `[$x, ...$a]` against PHP: the spread renumbers the keys
     * from 0, and the axioms of ListConcat must pin down every cell below the length, whatever
     * the junk beyond the length of the two lists.
     */
    public function testSpreadOfListsMatchesPhpArrays(): void
    {
        $pools = [
            'int' => [Sort::int(), [PHP_INT_MIN, PHP_INT_MAX, -1, 0, 1, 42]],
            'string' => [Sort::string(), ['', "a\0b", "\xC3\xA9", 'EUR', "\xFF", '0']],
            'float' => [Sort::float(), [0.0, -0.0, NAN, INF, -INF, 1.5]],
            'nullable int' => [Sort::nullable(Sort::int()), [null, 0, PHP_INT_MAX, -5]],
        ];
        mt_srand(17);
        foreach ($pools as $name => [$elementSort, $pool]) {
            $listSort = Sort::list($elementSort);
            $encoding = new Encoding();
            $encoding->registerSort($listSort);
            $claims = [];
            $pairs = [[[], []], [array_slice($pool, 0, 2), []], [[], array_slice($pool, 0, 2)]];
            for ($i = 0; $i < 8; ++$i) {
                $pairs[] = [$this->randomList($pool), $this->randomList($pool)];
            }
            foreach ($pairs as [$first, $second]) {
                $x = $pool[mt_rand(0, count($pool) - 1)];
                $single = $this->valueTerm($elementSort, $x);
                $a = $this->definedList($encoding, $elementSort, $first);
                $b = $this->definedList($encoding, $elementSort, $second);
                $cases = [
                    [ListConcat::concat($encoding, $a, $b), [...$first, ...$second]],
                    [$encoding->define('list', Smt::listAppend($a, $single)), [...$first, $x]],
                    [ListConcat::concat($encoding, $encoding->define('list', Smt::listLiteral($listSort, [$single], $encoding->fresh('base', $listSort))), $a), [$x, ...$first]],
                ];
                foreach ($cases as [$term, $php]) {
                    $claims[] = sprintf('(= %s %d)', Smt::listLength($term)->smt, count($php));
                    foreach ($php as $key => $value) {
                        $claims[] = sprintf('(= %s %s)', Smt::listItem($term, Smt::int($key))->smt, $this->valueTerm($elementSort, $value)->smt);
                    }
                }
            }
            $declarations = (new ScriptRenderer())->declarations($encoding);
            $failed = [];
            foreach ($this->z3->holds($claims, $declarations, $encoding->commands()) as $position => $holds) {
                if (!$holds) {
                    $failed[] = $claims[$position];
                }
            }
            self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about spread lists of %s differ from PHP.', count($failed), count($claims), $name));
        }
    }
    /**
     * `in_array($needle, $list, true)` and, where the needle and the elements have the same
     * scalar type, `in_array($needle, $list)`, against PHP: floats are equal by IEEE (NAN is never
     * found, -0.0 is found as 0.0), strings compare byte for byte, and a nullable element is
     * compared with a null, an int or a nullable needle after lifting, as the translator does.
     * Each list is checked in a script of its own: with several lists in one script the solver
     * instantiates the quantifiers over all of them.
     */
    public function testInArrayOverListsMatchesPhp(): void
    {
        $pools = [
            'int' => [Sort::int(), [PHP_INT_MIN, PHP_INT_MAX, -1, 0, 1, 42]],
            'string' => [Sort::string(), ['', "a\0b", "\xC3\xA9", 'EUR', "\xFF", '0', '00']],
            'float' => [Sort::float(), [0.0, -0.0, NAN, INF, -INF, 1.5, PHP_FLOAT_MAX]],
            'bool' => [Sort::bool(), [true, false]],
            'nullable int' => [Sort::nullable(Sort::int()), [null, 0, PHP_INT_MAX, -5]],
            'nullable float' => [Sort::nullable(Sort::float()), [null, 0.0, -0.0, NAN, INF, 1.5]],
        ];

        mt_srand(29);
        foreach ($pools as $name => [$elementSort, $pool]) {
            $lists = [[], array_slice($pool, 0, 1), array_slice($pool, 0, 2), $pool];
            for ($i = 0; $i < 4; ++$i) {
                $lists[] = $this->randomList($pool);
            }

            $failed = [];
            $total = 0;
            foreach ($lists as $php) {
                $encoding = new Encoding();
                $encoding->registerSort(Sort::list($elementSort));
                $encoding->registerSort(Sort::nullable($elementSort->isNullable() ? ($elementSort->inner ?? $elementSort) : $elementSort));
                $list = $this->definedList($encoding, $elementSort, $php);

                $claims = [];
                foreach ($pool as $needle) {
                    $needleTerm = $this->valueTerm($elementSort, $needle);
                    $found = Smt::listContains($list, static fn (Term $item): Term => Smt::phpEquals($item, $needleTerm));
                    $claims[] = Smt::eq($found, Smt::bool(in_array($needle, $php, true)))->smt;
                    if (!$elementSort->isString() && !$elementSort->isNullable()) {
                        $claims[] = Smt::eq($found, Smt::bool(in_array($needle, $php)))->smt;
                    }

                    if ($elementSort->isNullable() && $needle !== null) {
                        $plain = $this->valueTerm($elementSort->inner ?? $elementSort, $needle);
                        $lifted = Smt::listContains($list, static fn (Term $item): Term => Smt::phpEquals($item, Smt::some($plain)));
                        $claims[] = Smt::eq($lifted, Smt::bool(in_array($needle, $php, true)))->smt;
                    }
                    if (!$elementSort->isNullable() && !$elementSort->isBool()) {
                        $maybe = Smt::some($needleTerm);
                        $claims[] = Smt::eq(
                            Smt::listContains($list, static fn (Term $item): Term => Smt::phpEquals(Smt::some($item), $maybe)),
                            Smt::bool(in_array($needle, $php, true)),
                        )->smt;
                        $none = Smt::none($maybe->sort);
                        $claims[] = Smt::eq(
                            Smt::listContains($list, static fn (Term $item): Term => Smt::phpEquals(Smt::some($item), $none)),
                            Smt::bool(false),
                        )->smt;
                    }
                }
                if ($elementSort->isNullable()) {
                    $claims[] = Smt::eq(Smt::listContains($list, static fn (Term $item): Term => Smt::isNone($item)), Smt::bool(in_array(null, $php, true)))->smt;
                }

                $total += count($claims);
                array_push($failed, ...$this->failedClaims($encoding, $claims));
            }

            self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about in_array() over lists of %s differ from PHP.', count($failed), $total, $name));
        }
    }

    /**
     * `array_sum()` over a `list<int>` against PHP: the sum of every prefix is `array_sum()` of
     * that prefix, and every prefix sum being an int is exactly `is_int(array_sum($list))`, which
     * is false for `[PHP_INT_MAX, 1, -1]` although its total fits.
     */
    public function testArraySumOverAListOfIntsMatchesPhp(): void
    {
        $pool = [PHP_INT_MIN, PHP_INT_MAX, -1, 0, 1, 2, 42, -42, 1000000, PHP_INT_MAX - 1];
        $lists = [
            [],
            [0],
            [-1, 5, 7],
            [PHP_INT_MAX, 0],
            [PHP_INT_MAX, 1, -1],
            [PHP_INT_MIN, -1],
            [-1, PHP_INT_MIN, 1],
            [PHP_INT_MIN, PHP_INT_MAX],
            [PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX],
            [PHP_INT_MAX - 1, 1],
            [PHP_INT_MAX - 1, 2],
        ];
        mt_srand(31);
        for ($i = 0; $i < 25; ++$i) {
            $lists[] = $this->randomList($pool);
        }
        for ($i = 0; $i < 25; ++$i) {
            $small = [];
            for ($k = mt_rand(0, 8); $k > 0; --$k) {
                $small[] = mt_rand(-1000, 1000);
            }
            $lists[] = $small;
        }

        $failed = [];
        $total = 0;
        $floats = 0;
        foreach ($lists as $php) {
            $encoding = new Encoding();
            $encoding->requireListSum();
            $list = $this->definedList($encoding, Sort::int(), $php);
            $claims = [];
            $isInt = is_int(array_sum($php));
            $floats += $isInt ? 0 : 1;
            $inRange = Smt::prefixSumsInRange($list);
            $claims[] = $isInt ? $inRange->smt : Smt::not($inRange)->smt;
            if ($isInt) {
                $claims[] = Smt::eq(Smt::prefixSum($list, Smt::listLength($list)), Smt::int(array_sum($php)))->smt;
                // Every prefix of a list that sums to an int sums to an int, to what PHP says.
                for ($n = 0; $n <= count($php); ++$n) {
                    $claims[] = Smt::eq(Smt::prefixSum($list, Smt::int($n)), Smt::int(array_sum(array_slice($php, 0, $n))))->smt;
                }
            }
            $total += count($claims);
            array_push($failed, ...$this->failedClaims($encoding, $claims));
        }

        self::assertGreaterThan(5, $floats, 'the lists include sums that PHP turns into floats');
        self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about array_sum() differ from PHP.', count($failed), $total));
    }

    /**
     * The range lemma of `array_sum()` is an assumption of every check of a method, so it is
     * compared with PHP: for bounded input lists (negative bound, a single value, the empty list,
     * very large bounds) the assertions stay consistent and the sum of every prefix is what PHP
     * computes, inside `[n * lo, n * hi]`.
     */
    public function testArraySumRangeLemmaMatchesPhp(): void
    {
        $bounds = [[-5, 5], [7, 7], [0, 0], [-1000, 3], [0, 4000000000000000000], [-4000000000000000000, 4000000000000000000], [PHP_INT_MIN, PHP_INT_MAX]];
        $domains = new DomainBuilder();
        // Closures, so that the int|float result of PHP is not narrowed to int by the analysis.
        $phpSum = static function (array $values, int $n): int|float {
            $sum = 0;
            foreach (array_slice($values, 0, $n) as $value) {
                $sum += $value;
            }
            return $sum;
        };
        $phpProduct = static fn (int|float $a, int|float $b): int|float => $a * $b;
        mt_srand(31);
        $total = 0;
        $failed = [];
        foreach ($bounds as [$lo, $hi]) {
            $lists = [[], [$lo], [$hi], [$lo, $hi, $lo]];
            for ($i = 0; $i < 4; ++$i) {
                $list = [];
                for ($k = mt_rand(0, 6); $k > 0; --$k) {
                    $list[] = mt_rand(0, 3) === 0 ? ($k % 2 === 0 ? $lo : $hi) : mt_rand($lo, $hi);
                }
                $lists[] = $list;
            }
            foreach ($lists as $php) {
                $spec = new VarSpec(Sort::list(Sort::int()), element: new VarSpec(Sort::int(), $lo, $hi));
                $encoding = new Encoding();
                $input = $encoding->declareInput('xs', $spec->sort);
                $encoding->assert($domains->constraint($spec, $input, true));
                $encoding->registerInput($input, $spec);
                $encoding->requireListSum();
                $elements = array_map(static fn (int $value): Term => Smt::int($value), $php);
                $encoding->assert(Smt::eq($input, Smt::listLiteral($spec->sort, $elements, $encoding->fresh('base', $spec->sort))));

                $claims = [];
                for ($n = 0; $n <= count($php); ++$n) {
                    $sum = $phpSum($php, $n);
                    $low = $phpProduct($n, $lo);
                    $high = $phpProduct($n, $hi);
                    if (is_int($low) && is_int($high)) {
                        self::assertTrue(is_int($sum) && $sum >= $low && $sum <= $high, 'the PHP sum is inside the bounds');
                    }
                    if (is_int($sum)) {
                        $claims[] = Smt::eq(Smt::prefixSum($input, Smt::int($n)), Smt::int($sum))->smt;
                    }
                }
                $total += count($claims);
                $claimsWithConsistency = [...$claims, 'false'];
                $failedForList = $this->failedClaims($encoding, $claimsWithConsistency);
                // The assertions are consistent: `false` is not provable from them.
                self::assertContains('false', $failedForList, 'the lemma contradicts a list of the domain');
                array_push($failed, ...array_values(array_filter($failedForList, static fn (string $claim): bool => $claim !== 'false')));
            }
        }

        self::assertGreaterThan(50, $total);
        self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d prefix sums differ from PHP.', count($failed), $total));
    }

    /**
     * `$a === $b` on lists of ints, strings, bools and nullable ints against PHP, for equal lists,
     * a prefix, one differing element, different lengths and the empty list, whatever the junk
     * beyond the length of each list. `$a === []` is `count($a) === 0`.
     */
    public function testIdenticalOnListsMatchesPhp(): void
    {
        $pools = [
            'int' => [Sort::int(), [PHP_INT_MIN, PHP_INT_MAX, -1, 0, 1, 42]],
            'string' => [Sort::string(), ['', "a\0b", "\xC3\xA9", 'EUR', "\xFF", '0', '00']],
            'bool' => [Sort::bool(), [true, false]],
            'nullable int' => [Sort::nullable(Sort::int()), [null, 0, PHP_INT_MAX, -5]],
        ];

        mt_srand(31);
        foreach ($pools as $name => [$elementSort, $pool]) {
            $lists = [[], array_slice($pool, 0, 1), array_slice($pool, 0, 2), array_slice($pool, 0, 4)];
            for ($i = 0; $i < 3; ++$i) {
                $lists[] = $this->randomList($pool);
            }
            $pairs = [];
            foreach ($lists as $first) {
                $pairs[] = [$first, $first];
                $pairs[] = [$first, [...$first, $pool[0]]];
                if ($first !== []) {
                    $changed = $first;
                    $changed[array_key_last($changed)] = $pool[mt_rand(0, count($pool) - 1)];
                    $pairs[] = [$first, $changed];
                    $pairs[] = [$first, array_slice($first, 1)];
                }
                $pairs[] = [$first, $lists[mt_rand(0, count($lists) - 1)]];
            }

            $failed = [];
            foreach ($pairs as [$first, $second]) {
                $encoding = new Encoding();
                $encoding->registerSort(Sort::list($elementSort));
                $a = $this->definedList($encoding, $elementSort, $first);
                $b = $this->definedList($encoding, $elementSort, $second);
                $claims = [
                    Smt::eq(Smt::listIdentical($a, $b), Smt::bool($first === $second))->smt,
                    Smt::eq(Smt::listIdentical($b, $a), Smt::bool($first === $second))->smt,
                    Smt::eq(Smt::eq(Smt::listLength($a), Smt::int(0)), Smt::bool($first === []))->smt,
                ];
                array_push($failed, ...$this->failedClaims($encoding, $claims));
            }

            self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d pairs of lists of %s differ from PHP.', count($failed), count($pairs), $name));
        }
    }

    /**
     * The tester of a union member is `is_int()`, `is_float()`, `is_string()` or `=== false` of its value, and
     * `===` between two unions is true exactly when PHP says so: 1 is not 1.0, NAN is not NAN, -0.0 is 0.0,
     * 'a' is not 'a ', and the literal `false` member of one union is the bool `false` of the other.
     */
    public function testUnionTestersAndIdentityMatchPhp(): void
    {
        $wide = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float()), new UnionMember(Sort::string()), new UnionMember(Sort::bool())]));
        $narrow = Sort::union(UnionSort::of([new UnionMember(Sort::string()), new UnionMember(Sort::float()), new UnionMember(Sort::bool(), false)]));
        $nullable = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool(), false), new UnionMember(Sort::bool(), true)]));
        $values = [0, 1, -1, PHP_INT_MAX, PHP_INT_MIN, 1.0, 0.0, -0.0, NAN, INF, -INF, 'a', '', '1', "a\0b", "\xC3\xA9", false, true];

        $encoding = new Encoding();
        foreach ([$wide, $narrow, $nullable] as $sort) {
            $encoding->registerSort($sort);
        }

        $claims = [];
        foreach ([$wide, $narrow, $nullable] as $sort) {
            foreach ($values as $value) {
                $term = $this->unionTerm($sort, $value);
                if ($term === null) {
                    continue;
                }
                foreach ($sort->union->members ?? [] as $position => $member) {
                    $isMember = match (true) {
                        $member->literal !== null => $value === $member->literal,
                        $member->sort->isInt() => is_int($value),
                        $member->sort->isFloat() => is_float($value),
                        $member->sort->isString() => is_string($value),
                        default => is_bool($value),
                    };
                    $claims[] = Smt::eq(Smt::unionIs($term, $position), Smt::bool($isMember))->smt;
                }
            }
        }
        foreach ([$wide, $narrow, $nullable] as $sort) {
            foreach ($values as $first) {
                foreach ($values as $second) {
                    $a = $this->unionTerm($sort, $first);
                    $b = $this->unionTerm($sort, $second);
                    if ($a !== null && $b !== null) {
                        $claims[] = Smt::eq(Smt::phpEquals($a, $b), Smt::bool($first === $second))->smt;
                    }
                }
            }
        }
        foreach ([[$wide, $narrow], [$narrow, $wide], [$wide, $nullable], [$nullable, $narrow]] as [$left, $right]) {
            foreach ($values as $first) {
                foreach ($values as $second) {
                    $a = $this->unionTerm($left, $first);
                    $b = $this->unionTerm($right, $second);
                    if ($a !== null && $b !== null) {
                        $claims[] = Smt::eq(Smt::unionEqualsAcross($a, $b), Smt::bool($first === $second))->smt;
                    }
                }
            }
        }

        self::assertGreaterThan(600, count($claims));
        self::assertSame([], array_slice($this->failedClaims($encoding, $claims), 0, 3), 'Some claims on unions differ from PHP.');
    }

    /**
     * `is_int()`, `is_float()`, `is_string()` and `is_bool()` of a union, of a nullable union and of the
     * view that keeps only some members answer what PHP answers for the same value, and the view still
     * holds the same value: the members of the smaller union are the members of the larger one, with
     * their payloads.
     */
    public function testTypeTestsAndNarrowedViewsOfUnionsMatchPhp(): void
    {
        $sorts = [
            Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float()), new UnionMember(Sort::string()), new UnionMember(Sort::bool())])),
            Sort::union(UnionSort::of([new UnionMember(Sort::string()), new UnionMember(Sort::float()), new UnionMember(Sort::bool(), false)])),
            Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::bool(), false), new UnionMember(Sort::bool(), true)])),
        ];
        $values = [0, 1, -1, PHP_INT_MAX, PHP_INT_MIN, 1.0, 0.0, -0.0, NAN, INF, -INF, 'a', '', '1', "a\0b", false, true];
        $kinds = ['int' => is_int(...), 'float' => is_float(...), 'string' => is_string(...), 'bool' => is_bool(...)];
        $encoding = new Encoding();
        $claims = [];
        foreach ($sorts as $sort) {
            $encoding->registerSort($sort);
            $encoding->registerSort(Sort::nullable($sort));
            $members = $sort->union->members ?? [];
            // Every non-empty set of members, by their position in the union.
            $subsets = [];
            for ($mask = 1; $mask < (1 << count($members)); ++$mask) {
                $subset = [];
                foreach ($members as $position => $member) {
                    if (($mask & (1 << $position)) !== 0) {
                        $subset[$position] = $member;
                    }
                }
                $subsets[] = $subset;
            }

            $none = Smt::none(Sort::nullable($sort));
            foreach ($kinds as $kind => $test) {
                $claims[] = Smt::eq(Smt::hasType($none, $kind), Smt::bool(false))->smt;
            }

            foreach ($values as $value) {
                $term = $this->unionTerm($sort, $value);
                if ($term === null) {
                    continue;
                }
                $position = null;
                foreach ($members as $at => $member) {
                    $isMember = match (true) {
                        $member->literal !== null => $value === $member->literal,
                        $member->sort->isInt() => is_int($value),
                        $member->sort->isFloat() => is_float($value),
                        $member->sort->isString() => is_string($value),
                        default => is_bool($value),
                    };
                    if ($isMember) {
                        $position = $at;
                        break;
                    }
                }
                self::assertNotNull($position);

                foreach ($kinds as $kind => $test) {
                    $claims[] = Smt::eq(Smt::hasType($term, $kind), Smt::bool($test($value)))->smt;
                    $claims[] = Smt::eq(Smt::hasType(Smt::some($term), $kind), Smt::bool($test($value)))->smt;
                }

                foreach ($subsets as $subset) {
                    if (!isset($subset[$position])) {
                        continue;
                    }
                    $view = Smt::restrictUnion($term, $subset);
                    $encoding->registerSort($view->sort);
                    foreach ($kinds as $kind => $test) {
                        $claims[] = Smt::eq(Smt::hasType($view, $kind), Smt::bool($test($value)))->smt;
                    }
                    // The same value as a member of the smaller union, which `===` tells apart from any other value.
                    $same = $this->unionTerm($view->sort, $value);
                    self::assertNotNull($same);
                    $claims[] = Smt::eq(Smt::phpEquals($view, $same), Smt::bool(!(is_float($value) && is_nan($value))))->smt;
                    foreach ($values as $other) {
                        $otherTerm = $this->unionTerm($view->sort, $other);
                        if ($otherTerm !== null) {
                            $claims[] = Smt::eq(Smt::phpEquals($view, $otherTerm), Smt::bool($value === $other))->smt;
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(1000, count($claims));
        self::assertSame([], array_slice($this->failedClaims($encoding, $claims), 0, 3), 'Some type tests or narrowed views of unions differ from PHP.');
    }

    /**
     * An operation on `int|float` operands, applied member by member by {@see UnionLift}, gives what PHP gives
     * for every pair of values: an int with an int stays an int, anything with a float is computed on floats
     * with the int converted first, and NAN, the infinities and both zeros behave as in PHP. Pairs of ints whose
     * result leaves the int range are left out: PHP then yields a float, which the overflow obligation reports.
     *
     * Limit: the per-member operations are written again here, so the translator's own dispatch (negation,
     * absolute value, casts, float tests) is covered by the rule fixtures, not by this comparison.
     */
    public function testLiftedOperationsOnIntOrFloatPromoteLikePhp(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float())]));
        $encoding = new Encoding();
        $encoding->registerSort($union);
        $lift = new UnionLift($encoding);
        $values = [0, 1, -1, 7, 9007199254740993, -9007199254740993, PHP_INT_MAX, PHP_INT_MIN, 1.0, 0.0, -0.0, 0.5, -2.5, 1.0E+300, NAN, INF, -INF];
        $toFloat = static fn (Term $term): Term => $term->sort->isFloat() ? $term : Smt::intToFloat($term);
        $arithmetic = [
            '+' => [static fn (mixed $a, mixed $b): int|float => $a + $b, 'add'],
            '-' => [static fn (mixed $a, mixed $b): int|float => $a - $b, 'sub'],
            '*' => [static fn (mixed $a, mixed $b): int|float => $a * $b, 'mul'],
        ];
        $comparisons = [
            '<' => [static fn (mixed $a, mixed $b): bool => $a < $b, 'fp.lt'],
            '<=' => [static fn (mixed $a, mixed $b): bool => $a <= $b, 'fp.leq'],
            '>' => [static fn (mixed $a, mixed $b): bool => $a > $b, 'fp.gt'],
            '>=' => [static fn (mixed $a, mixed $b): bool => $a >= $b, 'fp.geq'],
            '==' => [static fn (mixed $a, mixed $b): bool => $a == $b, 'fp.eq'],
        ];
        $claims = [];
        foreach ($values as $a) {
            foreach ($values as $b) {
                $left = $this->unionTerm($union, $a);
                $right = $this->unionTerm($union, $b);
                self::assertNotNull($left);
                self::assertNotNull($right);
                // The second operand is also tried as a plain term of its type, as in `$x * 2`.
                foreach ([[$left, $right], [$left, $this->valueTerm(is_int($b) ? Sort::int() : Sort::float(), $b)]] as $operands) {
                    foreach ($arithmetic as $operator => [$php, $floatOperation]) {
                        $expected = $php($a, $b);
                        if (is_int($a) && is_int($b) && is_float($expected)) {
                            continue;
                        }
                        $lifted = $lift->apply($operands, Smt::bool(true), static fn (array $members): Term => $members[0]->sort->isInt() && $members[1]->sort->isInt()
                            ? Smt::arithmetic($operator, $members[0], $members[1])
                            : Smt::fpArithmetic($floatOperation, $toFloat($members[0]), $toFloat($members[1])));
                        $claims[] = Smt::eq($lifted, $lifted->sort->isUnion() ? $this->unionTerm($lifted->sort, $expected) ?? throw new LogicException('Unexpected result type.') : $this->valueTerm($lifted->sort, $expected))->smt;
                    }
                    foreach ($comparisons as [$php, $floatFunction]) {
                        $lifted = $lift->apply($operands, Smt::bool(true), static fn (array $members): Term => $members[0]->sort->isInt() && $members[1]->sort->isInt()
                            ? ($floatFunction === 'fp.eq' ? Smt::eq($members[0], $members[1]) : Smt::compare(['fp.lt' => '<', 'fp.leq' => '<=', 'fp.gt' => '>', 'fp.geq' => '>='][$floatFunction], $members[0], $members[1]))
                            : Smt::fpCompare($floatFunction, $toFloat($members[0]), $toFloat($members[1])));
                        $claims[] = Smt::eq($lifted, Smt::bool($php($a, $b)))->smt;
                    }
                }
            }
        }
        self::assertGreaterThan(1000, count($claims));
        self::assertSame([], array_slice($this->failedClaims($encoding, $claims), 0, 3), 'Some lifted operations on int|float differ from PHP.');
    }

    /**
     * The unary operations and conversions of an `int|float` value, applied member by member, give what PHP gives:
     * the int member is converted to a float first (rounded to nearest even above 2**53), `floor()`, `ceil()` and
     * `sqrt()` always return a float, and the int member of `-` and `abs()` stays an int. `PHP_INT_MIN` is left
     * out of `-` and `abs()`: PHP then yields a float, which the overflow obligation reports.
     */
    public function testLiftedUnaryOperationsOnIntOrFloatMatchPhp(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float())]));
        $encoding = new Encoding();
        $encoding->registerSort($union);
        $lift = new UnionLift($encoding);
        $values = [0, 1, -1, 4, 9007199254740993, -9007199254740993, 9223372036854775806, PHP_INT_MAX, PHP_INT_MIN, 1.0, 0.0, -0.0, 0.5, -2.5, 1.0E+300, NAN, INF, -INF];
        $toFloat = static fn (Term $term): Term => $term->sort->isFloat() ? $term : Smt::intToFloat($term);
        $operations = [
            'unary -' => [static fn (mixed $a): int|float => -$a, static fn (Term $m): Term => $m->sort->isInt() ? Smt::negate($m) : Smt::fpUnary('fp.neg', $m), true],
            'abs' => [static fn (mixed $a): int|float => abs($a), static fn (Term $m): Term => $m->sort->isInt() ? Smt::ite(Smt::compare('>=', $m, Smt::int(0)), $m, Smt::negate($m)) : Smt::fpUnary('fp.abs', $m), true],
            '(float)' => [static fn (mixed $a): float => (float) $a, $toFloat, false],
            'floor' => [static fn (mixed $a): float => floor($a), static fn (Term $m): Term => Smt::fpRound('RTN', $toFloat($m)), false],
            'ceil' => [static fn (mixed $a): float => ceil($a), static fn (Term $m): Term => Smt::fpRound('RTP', $toFloat($m)), false],
            'sqrt' => [static fn (mixed $a): float => sqrt($a), static fn (Term $m): Term => Smt::fpSqrt($toFloat($m)), false],
            'is_nan' => [static fn (mixed $a): bool => is_nan($a), static fn (Term $m): Term => Smt::fpIs('fp.isNaN', $toFloat($m)), false],
            'is_infinite' => [static fn (mixed $a): bool => is_infinite($a), static fn (Term $m): Term => Smt::fpIs('fp.isInfinite', $toFloat($m)), false],
            'is_finite' => [static fn (mixed $a): bool => is_finite($a), static fn (Term $m): Term => Smt::not(Smt::any(Smt::fpIs('fp.isNaN', $toFloat($m)), Smt::fpIs('fp.isInfinite', $toFloat($m)))), false],
        ];
        $claims = [];
        foreach ($values as $a) {
            $operand = $this->unionTerm($union, $a);
            self::assertNotNull($operand);
            foreach ($operations as [$php, $member, $skipsTheMinimum]) {
                if ($skipsTheMinimum && $a === PHP_INT_MIN) {
                    continue;
                }
                $expected = $php($a);
                $lifted = $lift->apply([$operand], Smt::bool(true), static fn (array $members): Term => $member($members[0]));
                $claims[] = Smt::eq($lifted, match (true) {
                    is_bool($expected) => Smt::bool($expected),
                    $lifted->sort->isUnion() => $this->unionTerm($lifted->sort, $expected) ?? throw new LogicException('Unexpected result type.'),
                    default => $this->valueTerm($lifted->sort, $expected),
                })->smt;
            }
        }
        self::assertGreaterThan(100, count($claims));
        self::assertSame([], array_slice($this->failedClaims($encoding, $claims), 0, 3), 'Some lifted unary operations on int|float differ from PHP.');
    }

    /**
     * An `int|string` value converted to a string, member by member, is the decimal form of the int or the string itself.
     */
    public function testLiftedStringConversionOfIntOrStringMatchesPhp(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::string())]));
        $encoding = new Encoding();
        $encoding->registerSort($union);
        $lift = new UnionLift($encoding);
        $claims = [];
        foreach ([0, 7, -1, PHP_INT_MAX, PHP_INT_MIN, '', '12', 'abc', ' 1 '] as $value) {
            $operand = $this->unionTerm($union, $value);
            self::assertNotNull($operand);
            $lifted = $lift->apply([$operand], Smt::bool(true), static fn (array $members): Term => $members[0]->sort->isInt() ? Smt::call('php_int_to_string', Sort::string(), $members[0]) : $members[0]);
            $claims[] = Smt::eq($lifted, Smt::stringLiteral((string) $value))->smt;
        }
        self::assertSame([], $this->failedClaims($encoding, $claims), 'Some lifted string conversions differ from PHP.');
    }

    /**
     * The value as a term of the union, or null when it is not a member: an int needs an `int` member, `false`
     * needs a `bool` member or the literal `false` member.
     */
    private function unionTerm(Sort $union, mixed $value): ?Term
    {
        $definition = $union->union ?? throw new LogicException('A union sort is needed.');
        if (is_bool($value)) {
            $position = $definition->positionOf(Sort::bool()) ?? $definition->positionOf(Sort::bool(), $value);
            if ($position === null) {
                return null;
            }

            return $definition->members[$position]->hasPayload()
                ? Smt::unionValue($union, $position, Smt::bool($value))
                : Smt::unionValue($union, $position);
        }
        $sort = match (true) {
            is_int($value) => Sort::int(),
            is_float($value) => Sort::float(),
            default => Sort::string(),
        };
        $position = $definition->positionOf($sort);

        return $position === null ? null : Smt::unionValue($union, $position, $this->valueTerm($sort, $value));
    }

    /**
     * @param list<string> $claims
     * @return list<string> the claims that Z3 cannot prove
     */
    private function failedClaims(Encoding $encoding, array $claims): array
    {
        $declarations = (new ScriptRenderer())->declarations($encoding);
        $failed = [];
        foreach ($this->z3->holds($claims, $declarations, $encoding->commands()) as $position => $holds) {
            if (!$holds) {
                $failed[] = $claims[$position];
            }
        }

        return $failed;
    }

    /**
     * @param list<mixed> $values
     */
    private function definedList(Encoding $encoding, Sort $elementSort, array $values): Term
    {
        $elements = [];
        foreach ($values as $value) {
            $elements[] = $this->valueTerm($elementSort, $value);
        }
        $listSort = Sort::list($elementSort);

        return $encoding->define('list', Smt::listLiteral($listSort, $elements, $encoding->fresh('base', $listSort)));
    }
    /**
     * @param list<mixed> $pool
     *
     * @return list<mixed>
     */
    private function randomList(array $pool): array
    {
        $list = [];
        for ($k = mt_rand(0, 5); $k > 0; --$k) {
            $list[] = $pool[mt_rand(0, count($pool) - 1)];
        }

        return $list;
    }
    /**
     * @param array<string, mixed> $values
     */
    private function shapeLiteral(Sort $sort, array $values): Term
    {
        $shape = $sort->shape ?? throw new LogicException('A shape sort is needed.');

        return Smt::shape($sort, array_map(
            fn (string $key): Term => $this->valueTerm($shape->fields[$key], $values[$key]),
            $shape->keys(),
        ));
    }

    private function valueTerm(Sort $sort, mixed $value): Term
    {
        return match (true) {
            $sort->isNullable() && $value === null => Smt::none($sort),
            $sort->isNullable() && $sort->inner !== null => Smt::some($this->valueTerm($sort->inner, $value)),
            is_int($value) => Smt::int($value),
            is_float($value) => Smt::floatLiteral($value),
            is_string($value) => Smt::stringLiteral($value),
            is_bool($value) => Smt::bool($value),
            default => throw new LogicException('Unsupported value.'),
        };
    }

    /**
     * `count()`, `$map[$key]`, `isset()`, `array_key_exists()`, `in_array()` and the order of the keys,
     * through the terms that the translator emits, against PHP arrays built from the same keys. The key
     * pool is the one of the conversion rules: ints, decimal strings that PHP turns into ints ('1', '-1'),
     * and the strings that it keeps ('01', '-0', '+1', ' 1', '1.0', the 2^63 boundary). A map reads a PHP key
     * as the string it stands for, so a read with '1' finds the key written as `1` and a read with '01' does
     * not. The map is a literal over a junk base: nothing outside its keys may be read.
     */
    public function testMapReadsMatchPhpArrays(): void
    {
        $stringKeys = [1, '1', '01', '-0', 0, '0', -1, '-1', 'a', '', ' 1', '1 ', '+1', '1.0', '1e3', 'b', "a\0b", "\xC3\xA9", '9223372036854775807', '9223372036854775808', '-9223372036854775808', '-9223372036854775809', PHP_INT_MAX, PHP_INT_MIN, 42, '42'];
        $intKeys = [0, 1, -1, 2, 42, PHP_INT_MAX, PHP_INT_MIN, 4611686018427387904, -5];
        $values = [0, 1, -7, PHP_INT_MAX, PHP_INT_MIN, 100];

        mt_srand(23);
        $formulas = [];
        foreach (['string' => [Sort::string(), $stringKeys], 'int' => [Sort::int(), $intKeys]] as $name => [$keySort, $pool]) {
            $mapSort = Sort::map($keySort, Sort::int());
            $encoding = new Encoding();
            $encoding->registerSort($mapSort);
            $declarations = [...(new ScriptRenderer())->declarations($encoding), sprintf('(declare-const base %s)', $mapSort->smt)];
            $base = Smt::symbol('base', $mapSort);

            $arrays = [[]];
            for ($i = 0; $i < 16; ++$i) {
                $array = [];
                foreach (range(1, mt_rand(1, 6)) as $ignored) {
                    $array[$pool[mt_rand(0, count($pool) - 1)]] = $values[mt_rand(0, count($values) - 1)];
                }
                $arrays[] = $array;
            }
            if ($keySort->isString()) {
                $arrays[] = [(string) PHP_INT_MAX => 5, '9223372036854775808' => 6];
                $overwritten = ['1' => 1, '01' => 2];
                $overwritten[1] = 3;
                $arrays[] = $overwritten;
            }

            foreach ($arrays as $php) {
                $term = $this->mapLiteral($mapSort, $php, $base);
                $claims = [sprintf('(= %s %d)', Smt::mapLength($term)->smt, count($php))];

                // The keys come back in insertion order, as the strings that PHP prints for them.
                foreach (array_keys($php) as $position => $key) {
                    $claims[] = Smt::eq(Smt::mapKeyAt($term, Smt::int($position)), $this->keyTerm($keySort, $key))->smt;
                }

                foreach ($pool as $probe) {
                    $key = $this->keyTerm($keySort, $probe);
                    $claims[] = Smt::eq(Smt::mapHasKey($term, $key), Smt::bool(array_key_exists($probe, $php)))->smt;
                    if (array_key_exists($probe, $php)) {
                        $claims[] = Smt::eq(Smt::mapValue($term, $key), Smt::int($php[$probe]))->smt;
                    }
                    // `$map[$probe] ?? -3`
                    $coalesced = Smt::ite(Smt::mapHasKey($term, $key), Smt::mapValue($term, $key), Smt::int(-3));
                    $claims[] = Smt::eq($coalesced, Smt::int($php[$probe] ?? -3))->smt;
                }

                foreach ([...$values, 3, -3] as $needle) {
                    $claims[] = Smt::eq(
                        Smt::mapContains($term, static fn (Term $value): Term => Smt::phpEquals($value, Smt::int($needle))),
                        Smt::bool(in_array($needle, $php, true)),
                    )->smt;
                }

                foreach ($claims as $claim) {
                    $formulas[$name][] = [$claim, $declarations];
                }
            }
        }

        foreach ($formulas as $name => $claims) {
            $declarations = $claims[0][1];
            $texts = array_map(static fn (array $claim): string => $claim[0], $claims);
            $failed = [];
            foreach ($this->z3->holds($texts, $declarations) as $position => $holds) {
                if (!$holds) {
                    $failed[] = $texts[$position];
                }
            }
            self::assertSame([], array_slice($failed, 0, 5), sprintf('%d of %d claims about maps with %s keys differ from PHP.', count($failed), count($texts), $name));
        }
    }

    /**
     * `$map[$key] = $value` on a map, through `Smt::emptyMapOf()`, `Smt::mapLiteral()` and `Smt::mapPut()`, against
     * the PHP array built by the same writes: an existing key keeps its position and takes the new value, a new key
     * goes to the end, and `1` and `'1'` are the same key. After every write the count, the order of the keys, the
     * presence and the value of every key of the pool, and `in_array()` are those of PHP.
     */
    public function testMapWritesMatchPhpArrays(): void
    {
        $stringKeys = [1, '1', '01', '-0', 0, '0', -1, 'a', '', ' 1', 'b', '9223372036854775807', '9223372036854775808', PHP_INT_MIN];
        $intKeys = [0, 1, -1, 2, 42, PHP_INT_MAX, PHP_INT_MIN, -5];
        $values = [0, 1, -7, PHP_INT_MAX, 100];

        mt_srand(29);
        foreach (['string' => [Sort::string(), $stringKeys], 'int' => [Sort::int(), $intKeys]] as $name => [$keySort, $pool]) {
            $mapSort = Sort::map($keySort, Sort::int());
            $encoding = new Encoding();
            $encoding->registerSort($mapSort);
            $declarations = [...(new ScriptRenderer())->declarations($encoding), sprintf('(declare-const base %s)', $mapSort->smt)];
            $base = Smt::symbol('base', $mapSort);

            $definitions = [];
            $claims = [];
            for ($run = 0; $run < 14; ++$run) {
                $php = [];
                $definitions[] = sprintf('(define-fun %s_%d_0 () %s %s)', $name, $run, $mapSort->smt, Smt::emptyMapOf($mapSort, $base)->smt);
                $steps = $run === 0 ? 0 : mt_rand(1, 7);
                $current = Smt::symbol(sprintf('%s_%d_0', $name, $run), $mapSort);
                for ($step = 1; $step <= $steps; ++$step) {
                    $key = $pool[mt_rand(0, count($pool) - 1)];
                    $value = $values[mt_rand(0, count($values) - 1)];
                    $php[$key] = $value;
                    $next = sprintf('%s_%d_%d', $name, $run, $step);
                    $definitions[] = sprintf('(define-fun %s () %s %s)', $next, $mapSort->smt, Smt::mapPut($current, $this->keyTerm($keySort, $key), Smt::int($value))->smt);
                    $current = Smt::symbol($next, $mapSort);

                    $claims = [...$claims, ...$this->claimsAboutAMap($current, $keySort, $php, $pool, $values)];
                }
                $claims = [...$claims, ...$this->claimsAboutAMap($current, $keySort, $php, $pool, $values)];
            }

            // A literal of distinct keys is the writes of those keys in order.
            $literalKeys = $keySort->isString() ? ['b', '01', 'a', '1'] : [5, -1, 0, PHP_INT_MAX];
            $php = [];
            foreach ($literalKeys as $position => $key) {
                $php[$key] = $values[$position];
            }
            $literal = Smt::mapLiteral($mapSort, array_map(fn (int|string $key): Term => $this->keyTerm($keySort, $key), $literalKeys), array_map(static fn (int $value): Term => Smt::int($value), array_slice($values, 0, count($literalKeys))), $base);
            $definitions[] = sprintf('(define-fun %s_literal () %s %s)', $name, $mapSort->smt, $literal->smt);
            $claims = [...$claims, ...$this->claimsAboutAMap(Smt::symbol($name . '_literal', $mapSort), $keySort, $php, $pool, $values)];

            $failed = [];
            foreach ($this->z3->holds($claims, $declarations, $definitions) as $position => $holds) {
                if (!$holds) {
                    $failed[] = $claims[$position];
                }
            }
            self::assertSame([], array_slice($failed, 0, 5), sprintf('%d of %d claims about writes to maps with %s keys differ from PHP.', count($failed), count($claims), $name));
            self::assertGreaterThan(300, count($claims));
        }
    }

    /**
     * `$a === $b` on maps, through `Smt::mapIdentical()` (two maps) and `Smt::mapIdenticalToLiteral()` (a map and a
     * literal), against PHP's `===` on the arrays built by the same writes: the keys must come in the same order, an
     * overwrite keeps the position of its key, and a different value or key makes the arrays differ.
     */
    public function testMapIdentityMatchesPhpArrays(): void
    {
        mt_srand(37);
        foreach (['string' => [Sort::string(), ['a', 'b', '1', '01', '']], 'int' => [Sort::int(), [0, 1, -1, PHP_INT_MAX]]] as $name => [$keySort, $pool]) {
            $mapSort = Sort::map($keySort, Sort::int());
            $encoding = new Encoding();
            $encoding->registerSort($mapSort);
            $declarations = [...(new ScriptRenderer())->declarations($encoding), sprintf('(declare-const base %s)', $mapSort->smt)];
            $base = Smt::symbol('base', $mapSort);
            $definitions = [];
            $arrays = [];
            for ($run = 0; $run < 45; ++$run) {
                $php = [];
                $current = sprintf('%s_%d_0', $name, $run);
                $definitions[] = sprintf('(define-fun %s () %s %s)', $current, $mapSort->smt, Smt::emptyMapOf($mapSort, $base)->smt);
                $steps = $run === 0 ? 0 : mt_rand(1, 5);
                for ($step = 1; $step <= $steps; ++$step) {
                    $key = $pool[mt_rand(0, count($pool) - 1)];
                    $value = mt_rand(0, 1);
                    $php[$key] = $value;
                    $next = sprintf('%s_%d_%d', $name, $run, $step);
                    $definitions[] = sprintf('(define-fun %s () %s %s)', $next, $mapSort->smt, Smt::mapPut(Smt::symbol($current, $mapSort), $this->keyTerm($keySort, $key), Smt::int($value))->smt);
                    $current = $next;
                }
                $arrays[] = [Smt::symbol($current, $mapSort), $php];
            }
            $claims = [];
            $identical = 0;
            foreach ($arrays as [$left, $leftPhp]) {
                foreach ($arrays as [$right, $rightPhp]) {
                    $expected = $leftPhp === $rightPhp;
                    $identical += $expected ? 1 : 0;
                    $claims[] = Smt::eq(Smt::mapIdentical($left, $right), Smt::bool($expected))->smt;
                    $keys = array_map(fn (int|string $key): Term => $this->keyTerm($keySort, $key), array_keys($rightPhp));
                    $values = array_map(static fn (int $value): Term => Smt::int($value), array_values($rightPhp));
                    $claims[] = Smt::eq(Smt::mapIdenticalToLiteral($left, $keys, $values), Smt::bool($expected))->smt;
                }
            }
            $failed = [];
            foreach ($this->z3->holds($claims, $declarations, $definitions) as $position => $holds) {
                if (!$holds) {
                    $failed[] = $claims[$position];
                }
            }
            self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about === on maps with %s keys differ from PHP.', count($failed), count($claims), $name));
            self::assertGreaterThan(3000, count($claims));
            self::assertGreaterThan(30, $identical, 'The corpus must hold many identical pairs.');
            self::assertLessThan(count($arrays) ** 2 / 2, $identical, 'The corpus must hold many different pairs.');
        }
    }

    /**
     * What PHP says about the array `$php`, as claims about the map term: count, the keys in order, and for every
     * key of the pool whether it is there and its value, and the search of values.
     *
     * @param array<array-key, int> $php
     * @param list<int|string> $pool
     * @param list<int> $values
     * @return list<string>
     */
    private function claimsAboutAMap(Term $map, Sort $keySort, array $php, array $pool, array $values): array
    {
        $claims = [sprintf('(= %s %d)', Smt::mapLength($map)->smt, count($php))];
        foreach (array_keys($php) as $position => $key) {
            $claims[] = Smt::eq(Smt::mapKeyAt($map, Smt::int($position)), $this->keyTerm($keySort, $key))->smt;
        }
        foreach ($pool as $probe) {
            $key = $this->keyTerm($keySort, $probe);
            $claims[] = Smt::eq(Smt::mapHasKey($map, $key), Smt::bool(array_key_exists($probe, $php)))->smt;
            if (array_key_exists($probe, $php)) {
                $claims[] = Smt::eq(Smt::mapValue($map, $key), Smt::int($php[$probe]))->smt;
            }
        }
        foreach ([...$values, 3] as $needle) {
            $claims[] = Smt::eq(
                Smt::mapContains($map, static fn (Term $value): Term => Smt::phpEquals($value, Smt::int($needle))),
                Smt::bool(in_array($needle, $php, true)),
            )->smt;
        }

        return $claims;
    }

    /**
     * The map `$php` as a term: the keys at their positions in insertion order, the position of each key,
     * and the values. The cells outside the keys are junk (`$base`) or absent (`pos` is -1).
     *
     * @param array<array-key, int> $php
     */
    private function mapLiteral(Sort $sort, array $php, Term $base): Term
    {
        $keys = sprintf('(%s_keys %s)', $sort->smt, $base->smt);
        $positions = sprintf('((as const (Array %s Int)) (- 1))', $sort->key?->smt);
        $values = sprintf('(%s_vals %s)', $sort->smt, $base->smt);
        $position = 0;
        foreach ($php as $key => $value) {
            $term = $this->keyTerm($sort->key ?? Sort::string(), $key)->smt;
            $keys = sprintf('(store %s %d %s)', $keys, $position, $term);
            $positions = sprintf('(store %s %s %d)', $positions, $term, $position);
            $values = sprintf('(store %s %s %d)', $values, $term, $value);
            ++$position;
        }

        return new Term(sprintf('(mk_%s %d %s %s %s)', $sort->smt, count($php), $keys, $positions, $values), $sort);
    }

    /**
     * The model of a PHP key: an int key is itself, and for a map with string keys it is the string
     * that PHP would print for it, which is what a read with that string finds.
     */
    private function keyTerm(Sort $keySort, int|string $key): Term
    {
        return $keySort->isString() ? Smt::stringLiteral((string) $key) : Smt::int((int) $key);
    }

    /**
     * @param list<string> $terms
     * @param list<string> $expected
     * @param list<string> $actual
     */
    private function assertSameResults(array $terms, array $expected, array $actual): void
    {
        self::assertCount(count($expected), $actual);

        $differences = [];
        foreach ($expected as $index => $value) {
            if ($actual[$index] !== $value) {
                $differences[] = sprintf('%s: PHP says %s, Z3 says %s', $terms[$index], $value, $actual[$index]);
            }
        }

        self::assertSame([], array_slice($differences, 0, 8), sprintf('%d of %d results differ from PHP.', count($differences), count($expected)));
    }

    /**
     * A list or a map under a wider element or value type (`list<int>` as `list<int|string>` or `list<?int>`,
     * `array<string, int>` as `array<string, int|string>`) is the same PHP array: the same count, the same keys in the
     * same order, the same value under each key, now held by a member of the union or a `some`. The claims read the
     * widened container at every position and at every key of the pool, as the translator does.
     */
    public function testWideningAContainerKeepsItsValuesLikePhp(): void
    {
        $union = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::string())]));
        $numbers = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float())]));
        $values = [0, 1, -7, PHP_INT_MAX, PHP_INT_MIN, 100];
        $lists = [[], [5], [PHP_INT_MIN, 0, PHP_INT_MAX], [1, 1, 1, 2]];
        $maps = [[], ['a' => 1], ['b' => 2, '01' => 3, 'a' => 4, 1 => 5], ['' => PHP_INT_MIN, 'x' => 0]];

        // The injection is the translator's own: ContainerWidening::inject() is what widening a container calls.
        $inject = [
            'int|string' => $union,
            'int|float' => $numbers,
            '?int' => Sort::nullable(Sort::int()),
            '?(int|string)' => Sort::nullable($union),
        ];

        foreach ($inject as $name => $target) {
            $encoding = new Encoding();
            $wrap = static fn (Term $value): Term => ContainerWidening::inject($encoding, $value, $target);
            $source = Sort::list(Sort::int());
            $wide = Sort::list($target);
            $encoding->registerSort($source);
            $encoding->registerSort($wide);
            $claims = [];
            foreach ($lists as $php) {
                $list = $this->definedList($encoding, Sort::int(), $php);
                $widened = ContainerWidening::widen($encoding, $list, $wide, $wrap);
                $claims[] = sprintf('(= %s %d)', Smt::listLength($widened)->smt, count($php));
                foreach ($php as $position => $value) {
                    $claims[] = Smt::eq(Smt::listItem($widened, Smt::int($position)), $wrap(Smt::int($value)))->smt;
                }
            }
            $failed = [];
            foreach ($this->z3->holds($claims, (new ScriptRenderer())->declarations($encoding), $encoding->commands()) as $position => $holds) {
                if (!$holds) {
                    $failed[] = $claims[$position];
                }
            }
            self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about a list<int> widened to %s differ from PHP.', count($failed), count($claims), $name));
        }

        foreach (['string' => [Sort::string(), ['a', 'b', '1', '01', '', 'x', 'zz']], 'int' => [Sort::int(), [0, 1, -1, 5, PHP_INT_MAX]]] as $keyName => [$keySort, $pool]) {
            foreach ($inject as $name => $target) {
                $encoding = new Encoding();
                $wrap = static fn (Term $value): Term => ContainerWidening::inject($encoding, $value, $target);
                $source = Sort::map($keySort, Sort::int());
                $wide = Sort::map($keySort, $target);
                $encoding->registerSort($source);
                $encoding->registerSort($wide);
                $claims = [];
                $keys = array_map(fn (int|string $key): Term => $this->keyTerm($keySort, $key), $pool);
                foreach ($keys as $key) {
                    $encoding->registerKey($key);
                }
                foreach ($maps as $php) {
                    $php = array_filter($php, static fn (int|string $key): bool => $keySort->isString() || is_int($key), ARRAY_FILTER_USE_KEY);
                    if ($keySort->isInt()) {
                        $php = array_combine(array_map(static fn (int|string $key): int => (int) $key + 3, array_keys($php)), $php);
                    }
                    $base = $encoding->fresh('base', $source);
                    $map = $encoding->define('map', $this->mapLiteral($source, $php, $base));
                    $widened = ContainerWidening::widen($encoding, $map, $wide, $wrap);
                    $claims[] = sprintf('(= %s %d)', Smt::mapLength($widened)->smt, count($php));
                    foreach (array_keys($php) as $position => $key) {
                        $claims[] = Smt::eq(Smt::mapKeyAt($widened, Smt::int($position)), $this->keyTerm($keySort, $key))->smt;
                        $claims[] = Smt::eq(Smt::mapValue($widened, $this->keyTerm($keySort, $key)), $wrap(Smt::int($php[$key])))->smt;
                    }
                    foreach ($pool as $probe) {
                        $claims[] = Smt::eq(Smt::mapHasKey($widened, $this->keyTerm($keySort, $probe)), Smt::bool(array_key_exists($probe, $php)))->smt;
                    }
                }
                $failed = [];
                foreach ($this->z3->holds($claims, (new ScriptRenderer())->declarations($encoding), $encoding->commands()) as $position => $holds) {
                    if (!$holds) {
                        $failed[] = $claims[$position];
                    }
                }
                self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about an array<%s, int> widened to %s differ from PHP.', count($failed), count($claims), $keyName, $name));
            }
        }
    }

    /**
     * What the translator's injection does to a value that is already a union or a nullable (`?int` as `?(int|string)`,
     * `int|string` as `int|string|float`, `?int|string` kept): the value and the member that holds it stay the
     * same, which is what PHP sees since it does not touch the value.
     */
    public function testInjectingAUnionOrNullableValueIntoAWiderTypeKeepsItLikePhp(): void
    {
        $small = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::string())]));
        $large = Sort::union(UnionSort::of([new UnionMember(Sort::int()), new UnionMember(Sort::float()), new UnionMember(Sort::string())]));
        $encoding = new Encoding();
        $nullableSmall = Sort::nullable($small);
        $nullableLarge = Sort::nullable($large);
        foreach ([$small, $large, $nullableSmall, $nullableLarge, Sort::nullable(Sort::int())] as $sort) {
            $encoding->registerSort($sort);
        }
        $intAt = $small->union?->positionOf(Sort::int()) ?? throw new LogicException('int is a member.');
        $stringAt = $small->union->positionOf(Sort::string()) ?? throw new LogicException('string is a member.');
        $wideInt = $large->union?->positionOf(Sort::int()) ?? throw new LogicException('int is a member.');
        $wideString = $large->union->positionOf(Sort::string()) ?? throw new LogicException('string is a member.');

        $claims = [];
        foreach ([0, -3, PHP_INT_MAX, PHP_INT_MIN] as $int) {
            $value = Smt::unionValue($small, $intAt, Smt::int($int));
            $wide = ContainerWidening::inject($encoding, $value, $large);
            $claims[] = Smt::unionIs($wide, $wideInt)->smt;
            $claims[] = Smt::eq(Smt::unionPayload($wide, $wideInt), Smt::int($int))->smt;
            $kept = Smt::unwrap(ContainerWidening::inject($encoding, Smt::some($value), $nullableLarge));
            $claims[] = Smt::unionIs($kept, $wideInt)->smt;
            $claims[] = Smt::eq(Smt::unionPayload($kept, $wideInt), Smt::int($int))->smt;
        }
        foreach (['', 'a', '01', "\0"] as $string) {
            $value = Smt::unionValue($small, $stringAt, Smt::stringLiteral($string));
            $wide = ContainerWidening::inject($encoding, $value, $large);
            $claims[] = Smt::unionIs($wide, $wideString)->smt;
            $claims[] = Smt::eq(Smt::unionPayload($wide, $wideString), Smt::stringLiteral($string))->smt;
        }
        $none = ContainerWidening::inject($encoding, Smt::none(Sort::nullable(Sort::int())), Sort::nullable($small));
        $claims[] = Smt::isNone($none)->smt;
        $some = ContainerWidening::inject($encoding, Smt::some(Smt::int(7)), Sort::nullable($small));
        $claims[] = Smt::eq(Smt::unwrap($some), Smt::unionValue($small, $intAt, Smt::int(7)))->smt;
        $claims[] = Smt::not(Smt::isNone($some))->smt;
        $nullableSource = Smt::some($value = Smt::unionValue($small, $stringAt, Smt::stringLiteral('x')));
        $both = ContainerWidening::inject($encoding, $nullableSource, $nullableLarge);
        $claims[] = Smt::unionIs(Smt::unwrap($both), $wideString)->smt;

        $failed = [];
        foreach ($this->z3->holds($claims, (new ScriptRenderer())->declarations($encoding), $encoding->commands()) as $position => $holds) {
            if (!$holds) {
                $failed[] = $claims[$position];
            }
        }
        self::assertSame([], array_slice($failed, 0, 3), sprintf('%d of %d claims about a widened value differ from PHP.', count($failed), count($claims)));
    }
}

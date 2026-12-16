<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\EnumCaseValue;
use PhpstanContracts\Translate\PhpValues;
use PhpstanContracts\Translate\RefusalRule;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The operand rules of the constant evaluator, each with an accepted and a refused case. The broad
 * comparison with PHP is the differential test; these pin the boundaries.
 */
final class PhpValuesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, mixed, mixed, RefusalRule}>
     */
    public static function refused(): iterable
    {
        yield 'string plus int' => ['+', '5', 1, RefusalRule::OperandType];
        yield 'bool plus int' => ['+', true, 1, RefusalRule::OperandType];
        yield 'division by zero' => ['/', 1, 0, RefusalRule::DivisionByZero];
        yield 'division by negative zero' => ['/', 1, -0.0, RefusalRule::DivisionByZero];
        yield 'modulo by zero' => ['%', 1, 0, RefusalRule::DivisionByZero];
        yield 'float modulo' => ['%', 1.5, 1, RefusalRule::FloatToInt];
        yield 'float power' => ['**', 2.0, 2, RefusalRule::FloatPower];
        yield 'negative exponent' => ['**', 2, -1, RefusalRule::FloatPower];
        yield 'overflowing power' => ['**', 2, 63, RefusalRule::FloatPower];
        yield 'zero to a negative power' => ['**', 0, -1, RefusalRule::ZeroNegativePower];
        yield 'negative shift' => ['<<', 1, -1, RefusalRule::NegativeShift];
        yield 'float concatenation' => ['.', 'v', 0.1, RefusalRule::FloatToString];
        yield 'array concatenation' => ['.', 'v', [1], RefusalRule::OperandType];
        yield 'float ordered with a word' => ['<', 0.3, '0.3!', RefusalRule::FloatToString];
        yield 'loose array comparison' => ['==', [1], [1], RefusalRule::LooseCompare];
        yield 'nan arrays' => ['===', [NAN], [NAN], RefusalRule::NanArrayIdentity];
        yield 'nan to bool' => ['xor', NAN, true, RefusalRule::NanToBool];
    }

    #[DataProvider('refused')]
    public function testAnOperandRuleRefuses(string $op, mixed $a, mixed $b, RefusalRule $rule): void
    {
        try {
            PhpValues::binary($op, $a, $b, 'The initializer of K::C');
            self::fail('The operands are refused.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame($rule, $refusal->rule, $refusal->getMessage());
            self::assertStringStartsWith('The initializer of K::C ', $refusal->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, mixed, mixed, mixed}>
     */
    public static function accepted(): iterable
    {
        yield 'int overflow gives a float' => ['+', PHP_INT_MAX, 1, (float) PHP_INT_MAX + 1];
        yield 'int power' => ['**', 2, 62, 4611686018427387904];
        yield 'negative int power' => ['**', -3, 3, -27];
        yield 'float equality with a word' => ['==', 0.1, '0.1!', false];
        yield 'inf equality' => ['==', INF, 'INF', true];
        yield 'arrays keep the left keys first' => ['+', [-5 => 'a'], [0 => 'x', 1 => 'y'], [-5 => 'a', 0 => 'x', 1 => 'y']];
        yield 'one nan array' => ['===', [NAN], [1], false];
        yield 'nan float' => ['===', NAN, NAN, false];
        yield 'case identity' => ['===', new EnumCaseValue('E', 'A'), new EnumCaseValue('e', 'A'), true];
        yield 'int concatenation' => ['.', 'v', 3, 'v3'];
        yield 'null concatenation' => ['.', null, 'x', 'x'];
    }

    #[DataProvider('accepted')]
    public function testAnAcceptedOperationIsPhps(string $op, mixed $a, mixed $b, mixed $expected): void
    {
        self::assertSame(PhpValues::canonical($expected), PhpValues::canonical(PhpValues::binary($op, $a, $b, 'K::C')));
    }

    public function testArraysAreBuiltWithPhpsNextIndex(): void
    {
        self::assertSame([-5 => 'a', -4 => 'b'], PhpValues::append([-5 => 'a'], 'b', 'K::C'));
        try {
            PhpValues::append([PHP_INT_MAX => 'a'], 'b', 'K::C');
            self::fail('The next element is occupied.');
        } catch (ConstantRefusal $refusal) {
            self::assertSame(RefusalRule::NextElementOccupied, $refusal->rule);
        }
        self::assertSame([1], array_keys(PhpValues::set([], PhpValues::key('1', 'K::C'), 'x', 'K::C')));
        self::assertSame(['01'], array_keys(PhpValues::set([], PhpValues::key('01', 'K::C'), 'x', 'K::C')));
        self::assertSame(1, PhpValues::key(true, 'K::C'));
    }

    public function testUnaryPlusRefusesNegativeZero(): void
    {
        self::assertSame(0.0, PhpValues::unaryPlus(0.0, 'K::C'));
        $this->expectException(ConstantRefusal::class);
        PhpValues::unaryPlus(-0.0, 'K::C');
    }

    public function testEscapes(): void
    {
        foreach (['"\u{zz}"', '"\u{}"', '"\u{ 41}"', '"\u{41"'] as $refused) {
            self::assertNotNull(PhpValues::invalidEscape($refused), $refused);
        }
        foreach (['"\\\u{zz}"', '"\u41"', '"\u{0041}"'] as $accepted) {
            self::assertNull(PhpValues::invalidEscape($accepted), $accepted);
        }
        self::assertSame('\400', PhpValues::octalOverflow('"\400"'));
        self::assertNull(PhpValues::octalOverflow('"\377\\\400"'));
    }

    /**
     * Literals over PHP_INT_MAX in base 16, 8 and 2 get the value of PHP's lexer, which php-parser's own
     * value differs from in about one case in four: compared with the literals compiled by this PHP.
     */
    public function testOverflowingLiteralsHaveTheValueOfPhpsLexer(): void
    {
        mt_srand(7);
        $literals = ['0o44517010266202474120023', '0x8000000000000000', '0b1' . str_repeat('0', 64), '077777777777777777777777', '1_000.5', '1e3'];
        for ($n = 0; $n < 300; $n++) {
            $literals[] = match ($n % 4) {
                0 => '0x' . self::digits('0123456789abcdef', mt_rand(16, 40)),
                1 => '0b1' . self::digits('01', mt_rand(64, 140)),
                2 => '0o7' . self::digits('01234567', mt_rand(22, 50)),
                default => '07' . self::digits('01234567', mt_rand(22, 50)),
            };
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'lit');
        file_put_contents($file, '<?php return [' . implode(', ', $literals) . '];');
        try {
            /** @var list<float|int> $php */
            $php = require $file;
        } finally {
            unlink($file);
        }
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        foreach ($literals as $index => $literal) {
            $statement = ($parser->parse('<?php ' . $literal . ';') ?? [])[0] ?? null;
            $node = $statement instanceof Expression ? $statement->expr : null;
            if (!$node instanceof Float_) {
                continue;
            }
            self::assertSame(bin2hex(pack('E', $php[$index])), bin2hex(pack('E', PhpValues::floatLiteral($node, 'K::C'))), $literal);
        }
    }

    public function testDescribeDoesNotDependOnThePrecisionSetting(): void
    {
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '5');
        try {
            self::assertSame('0.30000000000000004', PhpValues::describe(0.1 + 0.2));
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
    }

    private static function digits(string $alphabet, int $length): string
    {
        $digits = '';
        for ($i = 0; $i < $length; $i++) {
            $digits .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $digits;
    }
}

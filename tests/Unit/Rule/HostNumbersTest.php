<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Rule;

use PhpstanContracts\Rule\HostNumbers;
use PHPUnit\Framework\TestCase;

final class HostNumbersTest extends TestCase
{
    private const DIG = 15;

    private const EPSILON = 2.220446049250313E-16;

    private const MAX = 1.7976931348623157E+308;

    private const MIN = 2.2250738585072014E-308;

    public function testTheStandardNumbersGiveNoProblem(): void
    {
        self::assertNull(HostNumbers::problem(8, self::DIG, self::EPSILON, self::MAX, self::MIN));
    }

    public function testFourByteIntegersAreAnIntegerProblem(): void
    {
        self::assertSame('int', HostNumbers::problem(4, self::DIG, self::EPSILON, self::MAX, self::MIN));
    }

    public function testAnIntegerProblemComesBeforeAFloatProblem(): void
    {
        self::assertSame('int', HostNumbers::problem(4, 6, 1.0, 1.0, 1.0));
    }

    public function testEachFloatConstantChangedAloneIsAFloatProblem(): void
    {
        self::assertSame('float', HostNumbers::problem(8, 6, self::EPSILON, self::MAX, self::MIN));
        self::assertSame('float', HostNumbers::problem(8, self::DIG, 1.1920929E-7, self::MAX, self::MIN));
        self::assertSame('float', HostNumbers::problem(8, self::DIG, self::EPSILON, 3.4028234663852886E+38, self::MIN));
        self::assertSame('float', HostNumbers::problem(8, self::DIG, self::EPSILON, self::MAX, 1.1754943508222875E-38));
    }

    public function testTheMessagesEndWithWhatToDo(): void
    {
        $int = HostNumbers::message('int', 4);
        self::assertStringContainsString('this PHP has 4-byte integers', $int);
        self::assertStringEndsWith('Run PHPStan with a 64-bit PHP.', $int);

        $float = HostNumbers::message('float', 8);
        self::assertStringContainsString('PHP_FLOAT_DIG, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN', $float);
        self::assertStringEndsWith('Run PHPStan with a standard 64-bit PHP.', $float);
    }

    /**
     * Every CI job runs it: a job whose PHP had other numbers would fail here, and in every rule test.
     */
    public function testThePhpThatRunsTheTestsHasTheStandardNumbers(): void
    {
        self::assertNull(HostNumbers::problem(PHP_INT_SIZE, PHP_FLOAT_DIG, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN));
    }
}

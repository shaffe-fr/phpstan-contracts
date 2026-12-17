<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Exception\InvariantViolation;
use PhpstanContracts\Tests\Fixtures\Lookups\LookupBase;
use PhpstanContracts\Translate\Dependencies;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\Platform;
use PHPStan\Testing\PHPStanTestCase;
use RuntimeException;

/**
 * The platform of the encoding in progress lives in Lookups, and every platform value read through it
 * is recorded, so that a result kept across methods tells which platform it holds on.
 */
final class LookupsPlatformTest extends PHPStanTestCase
{
    private Lookups $lookups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new Lookups(self::createReflectionProvider());
    }

    public function testOnPlatformSetsThePlatformForTheRunAndRestoresItAfterwards(): void
    {
        $seen = $this->lookups->onPlatform(Platform::Windows, fn (): Platform => $this->lookups->platform());

        self::assertSame(Platform::Windows, $seen);
        $this->assertNoPlatform();
    }

    public function testOnPlatformRestoresThePlatformWhenTheRunThrows(): void
    {
        $rejected = new RuntimeException('rejected');
        $thrown = null;
        try {
            $this->lookups->onPlatform(Platform::Linux, self::throwing($rejected));
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame($rejected, $thrown, 'the exception of the run goes through');
        $this->assertNoPlatform();
        self::assertSame(Platform::MacOs, $this->lookups->onPlatform(Platform::MacOs, fn (): Platform => $this->lookups->platform()));
    }

    public function testEncodingsForPlatformsDoNotNest(): void
    {
        $this->lookups->onPlatform(Platform::Linux, function (): void {
            try {
                $this->lookups->onPlatform(Platform::Linux, static fn (): null => null);
                self::fail('A nested encoding is a bug.');
            } catch (InvariantViolation $violation) {
                self::assertSame('The encoding for Linux started inside the encoding for Linux: encodings for platforms do not nest.', $violation->getMessage());
            }
            self::assertSame(Platform::Linux, $this->lookups->platform(), 'the refused nesting leaves the outer platform');
        });

        $this->assertNoPlatform();
    }

    public function testThePlatformIsABugToAskForOutsideAnEncoding(): void
    {
        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessage('No platform is set: a value that depends on the platform was asked for outside Lookups::onPlatform().');

        $this->lookups->platform();
    }

    public function testAPlatformConstantIsABugToReadOutsideAnEncoding(): void
    {
        try {
            $this->lookups->platformConstant('PHP_EOL');
            self::fail('A platform value read with no platform is a bug.');
        } catch (InvariantViolation) {
        }

        self::assertTrue($this->lookups->drain()->isEmpty(), 'nothing is recorded');
    }

    public function testAPlatformConstantGivesTheValueOfThePlatformAndRecordsTheRead(): void
    {
        $values = [];
        foreach (Platform::cases() as $platform) {
            $values[$platform->value] = $this->lookups->onPlatform($platform, fn (): string => $this->lookups->platformConstant('PHP_EOL'));
        }

        self::assertSame(['linux' => "\n", 'macos' => "\n", 'windows' => "\r\n"], $values);
        $dependencies = $this->lookups->drain();
        self::assertSame(['linux:PHP_EOL', 'macos:PHP_EOL', 'windows:PHP_EOL'], $dependencies->platformReads);
        self::assertTrue($dependencies->readsPlatform());
        self::assertSame([], $dependencies->files);
    }

    public function testAReadIsRecordedOnce(): void
    {
        $this->lookups->onPlatform(Platform::Windows, function (): void {
            $this->lookups->platformConstant('DIRECTORY_SEPARATOR');
            $this->lookups->platformConstant('DIRECTORY_SEPARATOR');
            $this->lookups->platformConstant('PATH_SEPARATOR');
        });

        self::assertSame(['windows:DIRECTORY_SEPARATOR', 'windows:PATH_SEPARATOR'], $this->lookups->drain()->platformReads);
    }

    public function testACaptureCarriesThePlatformReadsAndTheEnclosingFrameKeepsThem(): void
    {
        [[$value, $captured], $outer] = $this->lookups->onPlatform(Platform::MacOs, fn (): array => $this->lookups->capture(
            fn (): array => $this->lookups->capture(fn (): string => $this->lookups->platformConstant('PHP_SHLIB_SUFFIX')),
        ));

        self::assertSame('so', $value);
        self::assertSame(['macos:PHP_SHLIB_SUFFIX'], $captured->platformReads);
        self::assertSame(['macos:PHP_SHLIB_SUFFIX'], $outer->platformReads);
        self::assertSame(['macos:PHP_SHLIB_SUFFIX'], $this->lookups->drain()->platformReads);
    }

    public function testAComputationWithNoPlatformReadReadsNoPlatform(): void
    {
        [, $captured] = $this->lookups->onPlatform(Platform::Windows, fn (): array => $this->lookups->capture(
            fn (): bool => $this->lookups->hasClass(LookupBase::class),
        ));

        self::assertFalse($captured->readsPlatform());
        self::assertSame([], $captured->platformReads);
        self::assertNotSame([], $captured->files);
    }

    public function testAPlatformReadAloneIsNotEmpty(): void
    {
        self::assertTrue((new Dependencies())->isEmpty());
        self::assertFalse((new Dependencies([], [], [], ['linux:PHP_EOL']))->isEmpty());
    }

    public function testReplayingAnotherPlatformsReadsIsABug(): void
    {
        [, $captured] = $this->lookups->onPlatform(Platform::Windows, fn (): array => $this->lookups->capture(
            fn (): string => $this->lookups->platformConstant('PHP_EOL'),
        ));
        $this->lookups->drain();

        $this->lookups->onPlatform(Platform::Linux, function () use ($captured): void {
            try {
                $this->lookups->replay($captured);
                self::fail('A result computed for Windows is not reused for Linux.');
            } catch (InvariantViolation $violation) {
                self::assertSame('A result computed for Windows was reused for Linux: its memo is not keyed by platform.', $violation->getMessage());
            }
        });
        self::assertSame([], $this->lookups->drain()->platformReads, 'the refused replay records nothing');
    }

    public function testReplayingTheReadsOfTheSamePlatformRecordsThem(): void
    {
        [, $captured] = $this->lookups->onPlatform(Platform::Windows, fn (): array => $this->lookups->capture(
            fn (): string => $this->lookups->platformConstant('PHP_EOL'),
        ));
        $this->lookups->drain();

        $this->lookups->onPlatform(Platform::Windows, function () use ($captured): void {
            $this->lookups->replay($captured);
        });

        self::assertSame(['windows:PHP_EOL'], $this->lookups->drain()->platformReads);
    }

    public function testReplayingWithNoCurrentPlatformRecordsTheReads(): void
    {
        $this->lookups->replay(new Dependencies([], [], [], ['windows:PHP_EOL', 'linux:PHP_EOL']));

        self::assertSame(['windows:PHP_EOL', 'linux:PHP_EOL'], $this->lookups->drain()->platformReads);
    }

    /**
     * @return callable(): mixed
     */
    private static function throwing(RuntimeException $exception): callable
    {
        return static function () use ($exception): mixed {
            throw $exception;
        };
    }

    private function assertNoPlatform(): void
    {
        try {
            $this->lookups->platform();
            self::fail('No platform is current.');
        } catch (InvariantViolation) {
        }
    }
}

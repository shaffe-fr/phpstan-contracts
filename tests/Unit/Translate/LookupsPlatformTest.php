<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Exception\InvariantViolation;
use PhpstanContracts\Tests\Fixtures\Lookups\LookupBase;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\ConstantRefusal;
use PhpstanContracts\Translate\Dependencies;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\RefusalRule;
use PhpstanContracts\Translate\SourceFiles;
use PHPStan\Testing\PHPStanTestCase;
use RuntimeException;

/**
 * The platform of the encoding in progress lives in Lookups, and every platform value read through it
 * is recorded, so that a result kept across methods tells which platform it holds on. Lookups also
 * stores every memo, and keeps a result that read a platform value for that platform only.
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

    public function testAResultThatReadNoPlatformValueIsKeptForEveryPlatform(): void
    {
        $runs = 0;
        $compute = function () use (&$runs): bool {
            ++$runs;

            return $this->lookups->hasClass(LookupBase::class);
        };

        $values = [$this->lookups->onPlatform(Platform::Windows, fn (): bool => $this->lookups->remember('Test::memo', 'k', $compute))];
        $this->lookups->drain();
        $values[] = $this->lookups->onPlatform(Platform::Linux, fn (): bool => $this->lookups->remember('Test::memo', 'k', $compute));
        $values[] = $this->lookups->remember('Test::memo', 'k', $compute);

        self::assertSame([true, true, true], $values);
        self::assertSame(1, $runs);
        self::assertNotSame([], $this->lookups->drain()->files, 'each hit records what the result read');
    }

    public function testAResultThatReadAPlatformValueIsKeptForThatPlatformOnly(): void
    {
        $runs = 0;
        $compute = function () use (&$runs): string {
            ++$runs;

            return $this->lookups->platformConstant('PHP_EOL');
        };
        $remember = fn (Platform $platform): string => $this->lookups->onPlatform($platform, fn (): string => $this->lookups->remember('Test::memo', 'k', $compute));

        self::assertSame("\r\n", $remember(Platform::Windows));
        $this->lookups->drain();
        self::assertSame("\n", $remember(Platform::Linux), 'the entry of Windows is not found under Linux');
        self::assertSame(2, $runs);
        self::assertSame(['linux:PHP_EOL'], $this->lookups->drain()->platformReads);

        self::assertSame("\r\n", $remember(Platform::Windows));
        self::assertSame(2, $runs, 'the entry of Windows is found under Windows');
        self::assertSame(['windows:PHP_EOL'], $this->lookups->drain()->platformReads, 'the hit records the read of its platform');
        self::assertNull($this->lookups->memoized('Test::memo', 'k'), 'with no current platform, only an entry that read no platform value is found');
    }

    public function testAnEntryIsFoundOnlyForItsVersion(): void
    {
        $runs = 0;
        $compute = static function () use (&$runs): int {
            return ++$runs;
        };

        $values = [];
        foreach ([['Test::memo', 'v1'], ['Test::memo', 'v1'], ['Test::memo', 'v2'], ['Test::memo', 'v1'], ['Test::other', 'v1']] as [$memo, $version]) {
            $values[] = $this->lookups->remember($memo, 'k', $compute, $version);
        }

        // The entry of v2 replaced the one of v1, and each memo has its own entries.
        self::assertSame([1, 1, 2, 3, 4], $values);
    }

    public function testAComputationThatThrowsIsNotKeptAndWhatItReadIsRecorded(): void
    {
        $runs = 0;
        $rejected = new RuntimeException('rejected');
        $compute = function () use (&$runs, $rejected): never {
            ++$runs;
            $this->lookups->hasClass(LookupBase::class);

            throw $rejected;
        };

        foreach ([1, 2] as $attempt) {
            $thrown = null;
            try {
                $this->lookups->remember('Test::memo', 'k', $compute);
            } catch (RuntimeException $exception) {
                $thrown = $exception;
            }
            self::assertSame($rejected, $thrown, 'the exception of the computation goes through');
            self::assertSame($attempt, $runs, 'nothing was stored');
        }
        self::assertNotSame([], $this->lookups->drain()->files);
    }

    public function testAResultThatKeepRefusesIsNotStored(): void
    {
        $runs = 0;
        $compute = static function () use (&$runs): int {
            return ++$runs;
        };
        $keepEven = static fn (int $value): bool => $value % 2 === 0;

        $values = [];
        foreach ([1, 2, 3] as $call) {
            $values[] = $this->lookups->remember('Test::memo', 'k', $compute, keep: $keepEven);
        }

        self::assertSame([1, 2, 2], $values, 'the odd result is not stored, the even one is');
    }

    public function testTheMembersMemoKeepsARefusalOnlyWhenItIsMemoizable(): void
    {
        $evaluator = new ConstantEvaluator($this->lookups, new SourceFiles($this->lookups));
        $runs = ['kept' => 0, 'not kept' => 0];
        $refuse = static function (string $which, bool $memoizable) use (&$runs): \Closure {
            return static function () use ($which, $memoizable, &$runs): never {
                ++$runs[$which];

                throw new ConstantRefusal(RefusalRule::Budget, 'refused', memoizable: $memoizable);
            };
        };

        foreach ([1, 2] as $attempt) {
            foreach (['kept' => true, 'not kept' => false] as $which => $memoizable) {
                try {
                    $evaluator->member('Some\Holder', 'const', $which, $refuse($which, $memoizable));
                    self::fail('The member is refused.');
                } catch (ConstantRefusal) {
                }
            }
        }

        self::assertSame(['kept' => 1, 'not kept' => 2], $runs);
    }

    public function testTheMembersMemoDoesNotKeepACycleRefusal(): void
    {
        $evaluator = new ConstantEvaluator($this->lookups, new SourceFiles($this->lookups));
        $runs = 0;
        $read = static function () use ($evaluator, &$runs, &$read): mixed {
            ++$runs;

            return $evaluator->member('Some\Holder', 'const', 'A', $read);
        };

        foreach ([1, 2] as $attempt) {
            try {
                $evaluator->member('Some\Holder', 'const', 'A', $read);
                self::fail('A member that reads itself is refused.');
            } catch (ConstantRefusal $refusal) {
                self::assertSame(RefusalRule::Cycle, $refusal->rule);
                self::assertFalse($refusal->memoizable);
            }
            self::assertSame($attempt, $runs, 'the cycle refusal was not stored, so the next read evaluates again');
        }
    }

    public function testFreshMemosDoNotSeeTheEntriesMadeBefore(): void
    {
        $runs = 0;
        $compute = static function () use (&$runs): int {
            return ++$runs;
        };
        $this->lookups->remember('Test::memo', 'k', $compute);

        $inside = $this->lookups->withFreshMemos(fn (): array => [
            $this->lookups->remember('Test::memo', 'k', $compute),
            $this->lookups->remember('Test::memo', 'k', $compute),
        ]);

        self::assertSame([2, 2], $inside, 'an entry made before is not found, one made inside is');
        self::assertSame(1, $this->lookups->remember('Test::memo', 'k', $compute), 'the previous store is back, without the entry made inside');
    }

    public function testFreshMemosGiveThePreviousStoreBackWhenTheRunThrows(): void
    {
        $runs = 0;
        $compute = static function () use (&$runs): int {
            return ++$runs;
        };
        $this->lookups->remember('Test::memo', 'k', $compute);
        $rejected = new RuntimeException('rejected');

        try {
            $this->lookups->withFreshMemos(function () use ($compute, $rejected): never {
                $this->lookups->remember('Test::memo', 'other', $compute);

                throw $rejected;
            });
        } catch (RuntimeException $exception) {
            self::assertSame($rejected, $exception);
        }

        self::assertSame(1, $this->lookups->remember('Test::memo', 'k', $compute));
        self::assertSame(3, $this->lookups->remember('Test::memo', 'other', $compute), 'the entry made inside is gone');
    }

    public function testFreshMemosAreABugInsideAComputation(): void
    {
        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessage('Lookups::withFreshMemos() was called while a result is being computed: its entry would mix two memo stores.');

        $this->lookups->remember('Test::memo', 'k', fn (): mixed => $this->lookups->withFreshMemos(static fn (): null => null));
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

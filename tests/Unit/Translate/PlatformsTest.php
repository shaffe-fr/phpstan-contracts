<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\Platforms;
use PHPUnit\Framework\TestCase;

final class PlatformsTest extends TestCase
{
    public function testEveryPlatformIsOnByDefault(): void
    {
        $platforms = new Platforms(['linux' => true, 'macos' => true, 'windows' => true]);

        self::assertSame([Platform::Linux, Platform::MacOs, Platform::Windows], $platforms->targets());
        self::assertSame([], $platforms->turnedOff());
        self::assertSame('linux,macos,windows', $platforms->cacheValue());
    }

    public function testAMissingKeyCountsAsOn(): void
    {
        self::assertSame([Platform::Linux, Platform::MacOs, Platform::Windows], (new Platforms([]))->targets());
        self::assertSame([Platform::Linux, Platform::Windows], (new Platforms(['macos' => false]))->targets());
    }

    public function testEachKeyTurnedOffAlone(): void
    {
        $linux = new Platforms(['linux' => false, 'macos' => true, 'windows' => true]);
        self::assertSame([Platform::MacOs, Platform::Windows], $linux->targets());
        self::assertSame([Platform::Linux], $linux->turnedOff());
        self::assertSame('macos,windows', $linux->cacheValue());

        $macos = new Platforms(['linux' => true, 'macos' => false, 'windows' => true]);
        self::assertSame([Platform::Linux, Platform::Windows], $macos->targets());
        self::assertSame([Platform::MacOs], $macos->turnedOff());
        self::assertSame('linux,windows', $macos->cacheValue());

        $windows = new Platforms(['linux' => true, 'macos' => true, 'windows' => false]);
        self::assertSame([Platform::Linux, Platform::MacOs], $windows->targets());
        self::assertSame([Platform::Windows], $windows->turnedOff());
        self::assertSame('linux,macos', $windows->cacheValue());
    }

    public function testAllTurnedOffLeavesNoTarget(): void
    {
        $platforms = new Platforms(['linux' => false, 'macos' => false, 'windows' => false]);

        self::assertSame([], $platforms->targets());
        self::assertSame([Platform::Linux, Platform::MacOs, Platform::Windows], $platforms->turnedOff());
        self::assertSame('', $platforms->cacheValue());
    }

    public function testTheOrderIsAlwaysLinuxMacosWindows(): void
    {
        $platforms = new Platforms(['windows' => true, 'macos' => true, 'linux' => true]);

        self::assertSame([Platform::Linux, Platform::MacOs, Platform::Windows], $platforms->targets());
        self::assertSame('Linux, macOS and Windows', $platforms->describe([Platform::Windows, Platform::Linux, Platform::MacOs]));
        self::assertSame(
            'contracts.platforms.linux and contracts.platforms.windows',
            $platforms->settings([Platform::Windows, Platform::Linux]),
        );
    }

    public function testTheLabels(): void
    {
        self::assertSame('Linux', Platform::Linux->label());
        self::assertSame('macOS', Platform::MacOs->label());
        self::assertSame('Windows', Platform::Windows->label());
    }

    public function testDescribeJoinsWithCommasAndAnd(): void
    {
        $platforms = new Platforms();

        self::assertSame('', $platforms->describe([]));
        self::assertSame('Windows', $platforms->describe([Platform::Windows]));
        self::assertSame('Linux and macOS', $platforms->describe([Platform::Linux, Platform::MacOs]));
        self::assertSame('Linux, macOS and Windows', $platforms->describe(Platform::cases()));
    }

    public function testSettingsNameTheKeyOfEachPlatform(): void
    {
        $platforms = new Platforms();

        self::assertSame('contracts.platforms.windows', $platforms->settings([Platform::Windows]));
        self::assertSame(
            'contracts.platforms.linux and contracts.platforms.macos',
            $platforms->settings([Platform::Linux, Platform::MacOs]),
        );
        self::assertSame(
            'contracts.platforms.linux, contracts.platforms.macos and contracts.platforms.windows',
            $platforms->settings(Platform::cases()),
        );
    }
}

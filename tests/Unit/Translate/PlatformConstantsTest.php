<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use InvalidArgumentException;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlatformConstantsTest extends TestCase
{
    private const NAMES = ['PHP_EOL', 'DIRECTORY_SEPARATOR', 'PATH_SEPARATOR', 'PHP_OS_FAMILY', 'PHP_SHLIB_SUFFIX'];

    public function testTheTableHasTheFiveNamesAndTheThreePlatforms(): void
    {
        self::assertSame(self::NAMES, PlatformConstants::names());
        self::assertSame([Platform::Linux, Platform::MacOs, Platform::Windows], Platform::cases());
        foreach (self::NAMES as $name) {
            self::assertTrue(PlatformConstants::isModelled($name), $name);
            foreach (Platform::cases() as $platform) {
                self::assertNotSame('', PlatformConstants::valueOn($name, $platform), $name . ' on ' . $platform->label());
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function values(): iterable
    {
        yield 'PHP_EOL' => ['PHP_EOL', "\n", "\n", "\r\n"];
        yield 'DIRECTORY_SEPARATOR' => ['DIRECTORY_SEPARATOR', '/', '/', '\\'];
        yield 'PATH_SEPARATOR' => ['PATH_SEPARATOR', ':', ':', ';'];
        yield 'PHP_OS_FAMILY' => ['PHP_OS_FAMILY', 'Linux', 'Darwin', 'Windows'];
        yield 'PHP_SHLIB_SUFFIX' => ['PHP_SHLIB_SUFFIX', 'so', 'so', 'dll'];
    }

    #[DataProvider('values')]
    public function testTheValueOfEachPlatform(string $name, string $linux, string $macos, string $windows): void
    {
        self::assertSame($linux, PlatformConstants::valueOn($name, Platform::Linux));
        self::assertSame($macos, PlatformConstants::valueOn($name, Platform::MacOs));
        self::assertSame($windows, PlatformConstants::valueOn($name, Platform::Windows));
    }

    /**
     * This is the check that pins the Linux and macOS cells: it runs on every CI job, and each job compares
     * the column of its own system with the constants of the PHP it runs.
     */
    public function testTheCellsOfThePlatformOfThisJobAreTheConstantsOfThisPhp(): void
    {
        $platform = self::platformOfThisJob();
        if ($platform === null) {
            self::markTestSkipped(sprintf('PHP_OS_FAMILY is %s, which is not a modelled platform.', PHP_OS_FAMILY));
        }
        foreach (self::NAMES as $name) {
            self::assertSame(constant($name), PlatformConstants::valueOn($name, $platform), sprintf('%s on %s', $name, $platform->label()));
        }
    }

    public function testTheModelledNamesAreMatchedCaseSensitively(): void
    {
        self::assertFalse(PlatformConstants::isModelled('php_eol'));
        self::assertFalse(PlatformConstants::isModelled('PHP_OS'));
        self::assertFalse(PlatformConstants::isModelled('PHP_INT_MAX'));
    }

    public function testAnUnmodelledNameHasNoValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PlatformConstants::valueOn('PHP_OS', Platform::Linux);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function families(): iterable
    {
        yield 'PHP_OS' => ['PHP_OS', 'os'];
        foreach (['PHP_SAPI', 'PHP_CLI_PROCESS_TITLE', 'STDIN', 'STDOUT', 'STDERR'] as $name) {
            yield $name => [$name, 'sapi'];
        }
        foreach (['PHP_VERSION', 'PHP_MAJOR_VERSION', 'PHP_MINOR_VERSION', 'PHP_RELEASE_VERSION', 'PHP_VERSION_ID', 'PHP_EXTRA_VERSION', 'E_ALL', 'E_STRICT'] as $name) {
            yield $name => [$name, 'version'];
        }
        foreach (['PHP_DEBUG', 'PHP_ZTS', 'ZEND_DEBUG_BUILD', 'ZEND_THREAD_SAFE', 'ZEND_VM_KIND', 'PHP_MAXPATHLEN', 'PHP_FD_SETSIZE', 'PHP_BINARY', 'PHP_BINDIR', 'PHP_SBINDIR', 'PHP_LIBDIR', 'PHP_DATADIR', 'PHP_SYSCONFDIR', 'PHP_LOCALSTATEDIR', 'PHP_MANDIR', 'PHP_PREFIX', 'PHP_EXTENSION_DIR', 'PEAR_INSTALL_DIR', 'PEAR_EXTENSION_DIR', 'DEFAULT_INCLUDE_PATH', 'PHP_CONFIG_FILE_PATH', 'PHP_CONFIG_FILE_SCAN_DIR', 'PHP_BUILD_DATE', 'PHP_BUILD_PROVIDER'] as $name) {
            yield $name => [$name, 'build'];
        }
        yield 'PHP_WINDOWS_VERSION_MAJOR' => ['PHP_WINDOWS_VERSION_MAJOR', 'build'];
        yield 'PHP_WINDOWS_NT_SERVER' => ['PHP_WINDOWS_NT_SERVER', 'build'];
        yield 'PHP_WINDOWS_EVENT_CTRL_C' => ['PHP_WINDOWS_EVENT_CTRL_C', 'build'];
        yield 'a modelled name' => ['PHP_EOL', null];
        yield 'PHP_INT_MAX' => ['PHP_INT_MAX', null];
        yield 'another case' => ['php_os', null];
        yield 'a longer name that only starts like a name of a family' => ['PHP_OSX', null];
        yield 'the prefix must start the name' => ['MY_PHP_WINDOWS_VERSION_MAJOR', null];
    }

    #[DataProvider('families')]
    public function testTheFamilyOfARefusedName(string $name, ?string $family): void
    {
        self::assertSame($family, PlatformConstants::family($name));
    }

    public function testEveryFamilyHasAReasonThatEndsWithAFullStop(): void
    {
        foreach (['os', 'sapi', 'version', 'build'] as $family) {
            self::assertStringEndsWith('.', PlatformConstants::reason($family));
        }
    }

    public function testAnUnknownFamilyHasNoReason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PlatformConstants::reason('other');
    }

    private static function platformOfThisJob(): ?Platform
    {
        foreach (Platform::cases() as $platform) {
            if (PlatformConstants::valueOn('PHP_OS_FAMILY', $platform) === PHP_OS_FAMILY) {
                return $platform;
            }
        }

        return null;
    }
}

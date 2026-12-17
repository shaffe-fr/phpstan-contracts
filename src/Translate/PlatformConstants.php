<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use InvalidArgumentException;

/**
 * The built-in constants whose value depends on the system PHP runs on, with their value on each
 * platform, and the families of constants that stay refused.
 *
 * The values are written here as literals and never read from the PHP that runs the analysis: the
 * verdict must not depend on the analysing machine. `PlatformConstantsTest` compares each cell with
 * the constant of the PHP running the job, on every CI job.
 *
 * Names are matched case-sensitively, as PHP matches constants.
 */
final class PlatformConstants
{
    /**
     * @var array<string, array<string, string>> name => platform id => value
     */
    private const TABLE = [
        'PHP_EOL' => [
            'linux' => "\n",
            'macos' => "\n",
            'windows' => "\r\n",
        ],
        'DIRECTORY_SEPARATOR' => [
            'linux' => '/',
            'macos' => '/',
            'windows' => '\\',
        ],
        'PATH_SEPARATOR' => [
            'linux' => ':',
            'macos' => ':',
            'windows' => ';',
        ],
        'PHP_OS_FAMILY' => [
            'linux' => 'Linux',
            'macos' => 'Darwin',
            'windows' => 'Windows',
        ],
        'PHP_SHLIB_SUFFIX' => [
            'linux' => 'so',
            'macos' => 'so',
            'windows' => 'dll',
        ],
    ];

    /**
     * The constants that are refused, by family. The family decides the message.
     *
     * - `os`: the name of the system PHP was compiled on.
     * - `sapi`: how PHP is started.
     * - `version`: the PHP version.
     * - `build`: how PHP was built and installed.
     *
     * @var array<string, list<string>>
     */
    private const FAMILIES = [
        'os' => ['PHP_OS'],
        'sapi' => ['PHP_SAPI', 'PHP_CLI_PROCESS_TITLE', 'STDIN', 'STDOUT', 'STDERR'],
        'version' => [
            'PHP_VERSION', 'PHP_MAJOR_VERSION', 'PHP_MINOR_VERSION', 'PHP_RELEASE_VERSION', 'PHP_VERSION_ID',
            'PHP_EXTRA_VERSION', 'E_ALL', 'E_STRICT',
        ],
        'build' => [
            'PHP_DEBUG', 'PHP_ZTS', 'ZEND_DEBUG_BUILD', 'ZEND_THREAD_SAFE', 'ZEND_VM_KIND', 'PHP_MAXPATHLEN',
            'PHP_FD_SETSIZE', 'PHP_BINARY', 'PHP_BINDIR', 'PHP_SBINDIR', 'PHP_LIBDIR', 'PHP_DATADIR',
            'PHP_SYSCONFDIR', 'PHP_LOCALSTATEDIR', 'PHP_MANDIR', 'PHP_PREFIX', 'PHP_EXTENSION_DIR',
            'PEAR_INSTALL_DIR', 'PEAR_EXTENSION_DIR', 'DEFAULT_INCLUDE_PATH', 'PHP_CONFIG_FILE_PATH',
            'PHP_CONFIG_FILE_SCAN_DIR', 'PHP_BUILD_DATE', 'PHP_BUILD_PROVIDER',
        ],
    ];

    /**
     * Constants that only a Windows build defines, matched by prefix. They belong to the `build` family.
     */
    private const BUILD_PREFIXES = ['PHP_WINDOWS_VERSION_', 'PHP_WINDOWS_NT_', 'PHP_WINDOWS_EVENT_'];

    /**
     * The words that follow `it` in the body form of a refusal (`Constant PHP_SAPI is not part of the
     * verified subset: it depends on ...`).
     */
    private const REASONS = [
        'os' => 'is the name of the system PHP was compiled on, which is not always the system the code runs on.',
        'sapi' => 'depends on how PHP is started (from the command line, by PHP-FPM, by a web server module), not on the system.',
        'version' => 'depends on the PHP version that runs the code, and the extension does not tell PHP versions apart.',
        'build' => 'depends on how PHP was built and installed on the machine that runs the code.',
    ];

    /**
     * The names of the modelled constants.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::TABLE);
    }

    /**
     * Whether the proofs hold one value of the constant for each platform.
     */
    public static function isModelled(string $name): bool
    {
        return isset(self::TABLE[$name]);
    }

    /**
     * The value of a modelled constant on a platform.
     */
    public static function valueOn(string $name, Platform $platform): string
    {
        if (!isset(self::TABLE[$name])) {
            throw new InvalidArgumentException(sprintf('%s is not a platform constant.', $name));
        }

        return self::TABLE[$name][$platform->value];
    }

    /**
     * The family of a constant that stays refused (`os`, `sapi`, `version` or `build`), or null for any
     * other name, a modelled one included.
     */
    public static function family(string $name): ?string
    {
        foreach (self::FAMILIES as $family => $names) {
            if (in_array($name, $names, true)) {
                return $family;
            }
        }
        foreach (self::BUILD_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return 'build';
            }
        }

        return null;
    }

    /**
     * The reason clause of a family, which follows `it ` in the body form of its refusal and ends with a
     * full stop.
     */
    public static function reason(string $family): string
    {
        if (!isset(self::REASONS[$family])) {
            throw new InvalidArgumentException(sprintf('%s is not a family of platform constants.', $family));
        }

        return self::REASONS[$family];
    }
}

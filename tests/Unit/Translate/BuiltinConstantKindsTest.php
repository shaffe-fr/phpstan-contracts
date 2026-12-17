<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Tests\Support\BuiltinConstantKinds\Declarations;
use PhpstanContracts\Translate\BuiltinConstantKinds;
use PhpstanContracts\Translate\PlatformConstants;
use PhpstanContracts\Translate\ValueKinds;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;

/**
 * The generated table of the kinds of built-in constants agrees with the PHP that runs the test, for every
 * entry this PHP defines (an entry it does not define belongs to an extension that is not loaded). CI runs it
 * on every supported version and system.
 */
final class BuiltinConstantKindsTest extends TestCase
{
    public function testEveryGlobalConstantThisPhpDefinesHasTheKindOfTheTable(): void
    {
        // Read through get_defined_constants(), which unlike constant() does not report deprecated constants.
        $defined = [];
        foreach (get_defined_constants() as $name => $value) {
            $last = strrpos($name, '\\');
            $defined[$last === false ? $name : strtolower(substr($name, 0, $last)) . substr($name, $last)] = $value;
        }
        $checked = 0;
        foreach (BuiltinConstantKinds::GLOBALS as $name => $kind) {
            if (!array_key_exists($name, $defined)) {
                continue;
            }
            self::assertSame(self::kindName($kind), self::kindName(self::kindOf($defined[$name])), sprintf('The kind of %s.', $name));
            $checked++;
        }
        self::assertGreaterThan(1000, $checked, 'The core extensions define more than a thousand of the constants.');
    }

    public function testEveryClassConstantThisPhpDefinesHasTheKindOfTheTable(): void
    {
        $checked = 0;
        foreach (BuiltinConstantKinds::CLASS_CONSTANTS as $key => $kind) {
            [$class, $name] = explode('::', $key, 2);
            if (!class_exists($class, false) && !interface_exists($class, false) && !enum_exists($class, false)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            self::assertTrue($reflection->isInternal(), sprintf('%s is built into PHP.', $class));
            self::assertTrue($reflection->hasConstant($name), sprintf('%s::%s is defined.', $class, $name));
            $value = (new ReflectionClassConstant($class, $name))->getValue();
            self::assertSame(self::kindName($kind), self::kindName(self::kindOf($value)), sprintf('The kind of %s::%s.', $class, $name));
            $checked++;
        }
        self::assertGreaterThan(100, $checked, 'The core extensions define more than a hundred of the class constants.');
    }

    public function testKindsOfTheConstantsThatPhp83RegistersInC(): void
    {
        self::assertSame(ValueKinds::INT, BuiltinConstantKinds::ofGlobal('SCANDIR_SORT_NONE'));
        self::assertSame(ValueKinds::INT, BuiltinConstantKinds::ofGlobal('PASSWORD_BCRYPT_DEFAULT_COST'));
        self::assertSame(ValueKinds::STRING, BuiltinConstantKinds::ofGlobal('PASSWORD_DEFAULT'));
        self::assertSame(ValueKinds::STRING, BuiltinConstantKinds::ofGlobal('PASSWORD_BCRYPT'));
    }

    public function testKindsOfOrdinaryConstants(): void
    {
        self::assertSame(ValueKinds::INT, BuiltinConstantKinds::ofGlobal('JSON_THROW_ON_ERROR'));
        self::assertSame(ValueKinds::INT, BuiltinConstantKinds::ofGlobal('E_ERROR'));
        self::assertSame(ValueKinds::FLOAT, BuiltinConstantKinds::ofGlobal('M_PI'));
        self::assertSame(ValueKinds::INT, BuiltinConstantKinds::ofClassConstant('PDO', 'ATTR_ERRMODE'));
        self::assertSame(ValueKinds::INT, BuiltinConstantKinds::ofClassConstant('\pdo', 'ERRMODE_EXCEPTION'));
        self::assertSame(ValueKinds::STRING, BuiltinConstantKinds::ofClassConstant('DateTimeInterface', 'ATOM'));
        self::assertSame(ValueKinds::STRING, BuiltinConstantKinds::ofClassConstant('DateTime', 'ATOM'), 'An inherited constant has the kind of the one it inherits.');
        self::assertSame(ValueKinds::OBJECT, BuiltinConstantKinds::ofClassConstant('Random\IntervalBoundary', 'ClosedOpen'), 'An enum case is an object.');
    }

    public function testConstantsThatNotEveryBuildDefinesWithOneKindHaveNoKind(): void
    {
        $absent = [
            'GLOB_BRACE' => 'inside a preprocessor block',
            'PASSWORD_ARGON2I' => 'inside a preprocessor block',
            'LC_MESSAGES' => 'inside a preprocessor block',
            'PHP_WINDOWS_VERSION_MAJOR' => 'Windows only',
            'SID' => 'registered at run time',
            'MHASH_MD5' => 'a computed name',
            '__COMPILER_HALT_OFFSET__' => 'a computed name',
            'PHP_ZTS' => 'int on 8.3, bool from 8.4',
            'PHP_DEBUG' => 'int on 8.3, bool from 8.4',
            'ZEND_VM_KIND' => 'absent from 8.3 and 8.4',
            'PHPDBG_VERSION' => 'declared by a server API only',
            'PHPDBG_COLOR_PROMPT' => 'declared by a server API only',
        ];
        foreach ($absent as $name => $reason) {
            self::assertSame(ValueKinds::ANY, BuiltinConstantKinds::ofGlobal($name), sprintf('%s: %s.', $name, $reason));
        }
    }

    public function testConstantsWhoseValueDependsOnThePlatformOrTheBuildHaveNoKind(): void
    {
        foreach (Declarations::KINDLESS_GLOBALS as $name) {
            self::assertNotNull(PlatformConstants::family($name), $name . ' is refused by family.');
            self::assertSame(ValueKinds::ANY, BuiltinConstantKinds::ofGlobal($name), $name);
        }
        self::assertContains('E_STRICT', Declarations::KINDLESS_GLOBALS, 'PHP 8.4 deprecates E_STRICT, so reading it differs.');
    }

    /**
     * The extension refuses the value of these constants, but their kind is the same in every supported
     * version and on every system, which is all a file check needs.
     */
    public function testOtherConstantsRefusedByFamilyKeepTheirOneKind(): void
    {
        $kinds = [
            'E_ALL' => ValueKinds::INT,
            'ZEND_DEBUG_BUILD' => ValueKinds::BOOL,
            'ZEND_THREAD_SAFE' => ValueKinds::BOOL,
            'PHP_BINDIR' => ValueKinds::STRING,
            'PHP_EXTENSION_DIR' => ValueKinds::STRING,
            'DEFAULT_INCLUDE_PATH' => ValueKinds::STRING,
            'PEAR_INSTALL_DIR' => ValueKinds::STRING,
        ];
        foreach ($kinds as $name => $kind) {
            self::assertNotNull(PlatformConstants::family($name), $name . ' is refused by family.');
            self::assertSame($kind, BuiltinConstantKinds::ofGlobal($name), $name);
        }
    }

    /**
     * The constants modelled per platform are strings on every platform and every supported version: three
     * from the stubs, and DIRECTORY_SEPARATOR and PATH_SEPARATOR from the C registrations of 8.3.
     */
    public function testConstantsModelledPerPlatformAreStrings(): void
    {
        foreach (PlatformConstants::names() as $name) {
            self::assertSame(ValueKinds::STRING, BuiltinConstantKinds::ofGlobal($name), $name);
        }
    }

    public function testNamesAreReadAsPhpReadsThem(): void
    {
        self::assertSame(ValueKinds::ANY, BuiltinConstantKinds::ofGlobal('e_error'), 'A constant name has its case.');
        self::assertSame(ValueKinds::ANY, BuiltinConstantKinds::ofGlobal('Nope\E_ERROR'), 'A namespaced name is another constant.');
        self::assertSame(ValueKinds::ANY, BuiltinConstantKinds::ofClassConstant('PDO', 'attr_errmode'), 'A class constant name has its case.');
        self::assertSame(ValueKinds::ANY, BuiltinConstantKinds::ofClassConstant('Nope', 'ATOM'));
    }

    private static function kindOf(mixed $value): int
    {
        return match (true) {
            is_int($value) => ValueKinds::INT,
            is_float($value) => ValueKinds::FLOAT,
            is_string($value) => ValueKinds::STRING,
            is_bool($value) => ValueKinds::BOOL,
            $value === null => ValueKinds::NULL,
            is_array($value) => ValueKinds::ARRAY,
            default => ValueKinds::OBJECT,
        };
    }

    private static function kindName(int $kind): string
    {
        return match ($kind) {
            ValueKinds::INT => 'int',
            ValueKinds::FLOAT => 'float',
            ValueKinds::STRING => 'string',
            ValueKinds::BOOL => 'bool',
            ValueKinds::NULL => 'null',
            ValueKinds::ARRAY => 'array',
            ValueKinds::OBJECT => 'object',
            default => 'any',
        };
    }
}

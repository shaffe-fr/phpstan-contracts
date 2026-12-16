<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Tests\Support\BuiltinConstantKinds\Declarations;
use PhpstanContracts\Tests\Support\BuiltinConstantKinds\SourceScanner;
use PhpstanContracts\Translate\ValueKinds;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The scan of php-src that generates {@see \PhpstanContracts\Translate\BuiltinConstantKinds}, on snippets of
 * the php-src sources it reads.
 */
final class BuiltinConstantKindsGeneratorTest extends TestCase
{
    public function testHandWrittenRegistrationsOfDirC(): void
    {
        $code = <<<'C'
            PHP_MINIT_FUNCTION(dir)
            {
            	static char dirsep_str[2], pathsep_str[2];

            	dirsep_str[0] = DEFAULT_SLASH;
            	dirsep_str[1] = '\0';
            	REGISTER_STRING_CONSTANT("DIRECTORY_SEPARATOR", dirsep_str, CONST_PERSISTENT);

            	pathsep_str[0] = ZEND_PATHS_SEPARATOR;
            	pathsep_str[1] = '\0';
            	REGISTER_STRING_CONSTANT("PATH_SEPARATOR", pathsep_str, CONST_PERSISTENT);

            	REGISTER_LONG_CONSTANT("SCANDIR_SORT_ASCENDING",  PHP_SCANDIR_SORT_ASCENDING,  CONST_PERSISTENT);
            	REGISTER_LONG_CONSTANT("SCANDIR_SORT_DESCENDING", PHP_SCANDIR_SORT_DESCENDING, CONST_PERSISTENT);
            	REGISTER_LONG_CONSTANT("SCANDIR_SORT_NONE",       PHP_SCANDIR_SORT_NONE,       CONST_PERSISTENT);

            #ifdef HAVE_GLOB

            #ifdef GLOB_BRACE
            	REGISTER_LONG_CONSTANT("GLOB_BRACE", GLOB_BRACE, CONST_PERSISTENT);
            #else
            # define GLOB_BRACE 0
            #endif

            	REGISTER_LONG_CONSTANT("GLOB_ONLYDIR", GLOB_ONLYDIR, CONST_PERSISTENT);
            #endif /* HAVE_GLOB */

            	return SUCCESS;
            }
            C;
        self::assertSame([
            ['DIRECTORY_SEPARATOR', ValueKinds::STRING, 7],
            ['PATH_SEPARATOR', ValueKinds::STRING, 11],
            ['SCANDIR_SORT_ASCENDING', ValueKinds::INT, 13],
            ['SCANDIR_SORT_DESCENDING', ValueKinds::INT, 14],
            ['SCANDIR_SORT_NONE', ValueKinds::INT, 15],
        ], SourceScanner::registrations($code), 'The GLOB_* registrations are inside #ifdef blocks, nested.');
    }

    public function testHandWrittenRegistrationsOfPasswordC(): void
    {
        $code = <<<'C'
            PHP_MINIT_FUNCTION(password) /* {{{ */
            {
            	zend_hash_init(&php_password_algos, 4, NULL, ZVAL_PTR_DTOR, 1);
            	REGISTER_STRING_CONSTANT("PASSWORD_DEFAULT", "2y", CONST_CS | CONST_PERSISTENT);

            	if (FAILURE == php_password_algo_register("2y", &php_password_algo_bcrypt)) {
            		return FAILURE;
            	}
            	REGISTER_STRING_CONSTANT("PASSWORD_BCRYPT", "2y", CONST_CS | CONST_PERSISTENT);

            #if HAVE_ARGON2LIB
            	REGISTER_STRING_CONSTANT("PASSWORD_ARGON2I", "argon2i", CONST_CS | CONST_PERSISTENT);
            #endif

            	REGISTER_LONG_CONSTANT("PASSWORD_BCRYPT_DEFAULT_COST", PHP_PASSWORD_BCRYPT_COST, CONST_CS | CONST_PERSISTENT);
            	// REGISTER_LONG_CONSTANT("PASSWORD_COMMENTED_OUT", 1, CONST_PERSISTENT);
            	/* REGISTER_LONG_CONSTANT("PASSWORD_IN_A_BLOCK_COMMENT", 1, CONST_PERSISTENT); */
            	REGISTER_MAIN_STRINGL_CONSTANT("PASSWORD_MAIN_FORM", "a, b", sizeof("a, b") - 1,
            		CONST_PERSISTENT | CONST_NO_FILE_CACHE);
            	REGISTER_NS_DOUBLE_CONSTANT("Pass\\Word", "NS_FORM", 1.5, CONST_PERSISTENT);
            	REGISTER_BOOL_CONSTANT(name, 1, CONST_PERSISTENT);

            	return SUCCESS;
            }
            C;
        self::assertSame([
            ['PASSWORD_DEFAULT', ValueKinds::STRING, 4],
            ['PASSWORD_BCRYPT', ValueKinds::STRING, 9],
            ['PASSWORD_BCRYPT_DEFAULT_COST', ValueKinds::INT, 15],
            ['PASSWORD_MAIN_FORM', ValueKinds::STRING, 18],
            ['pass\word\NS_FORM', ValueKinds::FLOAT, 20],
        ], SourceScanner::registrations($code), 'Comments, blocks and a name that is not a literal give nothing.');
    }

    public function testARegistrationWithoutThePersistentFlagGivesNoKind(): void
    {
        $code = <<<'C'
            static void php_session_reset_id(void)
            {
            	REGISTER_STRINGL_CONSTANT("SID", ZSTR_VAL(var), ZSTR_LEN(var), 0);
            	REGISTER_STRING_CONSTANT("SID_CS", "", CONST_CS);
            }
            C;
        self::assertSame([], SourceScanner::registrations($code));
    }

    public function testFilesBuiltOnOneSystemOrForOneServerApiAndGeneratedFilesAreLeftOut(): void
    {
        self::assertTrue(SourceScanner::excluded('win32/signal.c'));
        self::assertTrue(SourceScanner::excluded('sapi/phpdbg/phpdbg.stub.php'));
        self::assertTrue(SourceScanner::excluded('sapi/cli/php_cli.c'));
        self::assertTrue(SourceScanner::excluded('ext/standard/basic_functions_arginfo.h'));
        self::assertFalse(SourceScanner::excluded('ext/standard/dir.c'));
        self::assertFalse(SourceScanner::excluded('ext/standard/dir.stub.php'));
        self::assertFalse(SourceScanner::excluded('main/main.stub.php'));
    }

    public function testAWin32RegistrationAndAPhpdbgStubGiveNoKind(): void
    {
        $root = sys_get_temp_dir() . '/phpstan-contracts-kinds-' . bin2hex(random_bytes(4));
        $files = [
            'main/php_version.h' => "#define PHP_VERSION \"8.3.99\"\n",
            'win32/signal.c' => "void f(void)\n{\n\tREGISTER_LONG_CONSTANT(\"PHP_WINDOWS_EVENT_CTRL_C\", PHP_WIN32_SIGNAL_CTRL_C, CONST_PERSISTENT);\n}\n",
            'sapi/phpdbg/phpdbg.stub.php' => "<?php\n\n/** @generate-class-entries */\n\n/** @var int */\nconst PHPDBG_COLOR_PROMPT = UNKNOWN;\n",
            'ext/standard/dir.c' => "void f(void)\n{\n\tREGISTER_LONG_CONSTANT(\"SCANDIR_SORT_NONE\", PHP_SCANDIR_SORT_NONE, CONST_PERSISTENT);\n}\n",
            'ext/standard/basic_functions_arginfo.h' => "\tREGISTER_LONG_CONSTANT(\"FROM_ARGINFO\", 1, CONST_PERSISTENT);\n",
        ];
        try {
            foreach ($files as $path => $code) {
                @mkdir(dirname($root . '/' . $path), 0777, true);
                file_put_contents($root . '/' . $path, $code);
            }
            $declarations = SourceScanner::scan($root);
            self::assertSame('php-8.3.99', $declarations->release);
            self::assertSame(['globals' => ['SCANDIR_SORT_NONE' => ValueKinds::INT], 'classes' => []], $declarations->kinds());
        } finally {
            foreach (array_keys($files) as $path) {
                @unlink($root . '/' . $path);
            }
            foreach (['main', 'win32', 'sapi/phpdbg', 'sapi', 'ext/standard', 'ext', ''] as $directory) {
                @rmdir($root . '/' . $directory);
            }
        }
    }

    public function testStubKindsComeFromTheTypeTheVarTagOrTheLiteral(): void
    {
        $code = <<<'PHP'
            <?php

            /** @generate-class-entries */

            /**
             * @var int
             * @cvalue E_ERROR
             */
            const E_ERROR = UNKNOWN;
            /** @var string */
            const PHP_EOL = UNKNOWN;
            const LITERAL_FLOAT = -1.5;
            const LITERAL_BOOL = false;
            /** @var mixed */
            const NOT_ONE_KIND = UNKNOWN;
            const UNKNOWN_VALUE = UNKNOWN;

            #ifdef LC_MESSAGES
            /**
             * @var int
             * @cvalue LC_MESSAGES
             */
            const LC_MESSAGES = UNKNOWN;
            #endif

            #ifndef PHP_WIN32
            # if HAVE_NESTED
            /** @var int */
            const NESTED = UNKNOWN;
            # endif
            /** @var int */
            const AFTER_NESTED = UNKNOWN;
            #endif

            /** @var bool */
            const AFTER_BLOCKS = UNKNOWN;

            class PDO
            {
                /** @cvalue PDO_PARAM_BOOL */
                public const int PARAM_BOOL = UNKNOWN;
                /** @var int */
                public const ATTR_ERRMODE = UNKNOWN;
                public const NULL_NATURAL = 0;
            #ifdef PDO_ONLY_SOME
                /** @var int */
                public const CONDITIONAL = UNKNOWN;
            #endif
            }

            enum Level: string
            {
                case Low = 'low';
            }
            PHP;
        $stub = SourceScanner::stub($code);
        self::assertSame([
            ['E_ERROR', ValueKinds::INT],
            ['PHP_EOL', ValueKinds::STRING],
            ['LITERAL_FLOAT', ValueKinds::FLOAT],
            ['LITERAL_BOOL', ValueKinds::BOOL],
            ['NOT_ONE_KIND', null],
            ['UNKNOWN_VALUE', null],
            ['AFTER_BLOCKS', ValueKinds::BOOL],
        ], $stub['globals']);
        self::assertSame([
            ['name' => 'pdo', 'parents' => [], 'constants' => [['PARAM_BOOL', ValueKinds::INT], ['ATTR_ERRMODE', ValueKinds::INT], ['NULL_NATURAL', ValueKinds::INT]]],
            ['name' => 'level', 'parents' => [], 'constants' => [['Low', ValueKinds::OBJECT]]],
        ], $stub['classes']);
    }

    public function testAClassConstantGetsTheKindItInherits(): void
    {
        $code = <<<'PHP'
            <?php

            namespace Date;

            interface DateTimeInterface
            {
                /** @var string */
                public const ATOM = "Y-m-d\\TH:i:sP";
            }

            class DateTime implements DateTimeInterface
            {
            }

            class Child extends DateTime
            {
                /** @var int */
                public const ATOM = UNKNOWN;
            }
            PHP;
        $declarations = new Declarations('php-8.3.99');
        $declarations->addStub('ext/date/php_date.stub.php', SourceScanner::stub($code));
        self::assertSame([
            'date\datetimeinterface::ATOM' => ValueKinds::STRING,
            'date\datetime::ATOM' => ValueKinds::STRING,
            'date\child::ATOM' => ValueKinds::INT,
        ], $declarations->kinds()['classes']);
    }

    public function testAStubAndARegistrationThatDisagreeStopTheGenerator(): void
    {
        $declarations = new Declarations('php-8.3.99');
        $declarations->addStub('ext/standard/dir.stub.php', ['globals' => [['SCANDIR_SORT_NONE', ValueKinds::STRING]], 'classes' => []]);
        $declarations->addRegistration('SCANDIR_SORT_NONE', ValueKinds::INT, 'ext/standard/dir.c:136');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('php-8.3.99: the stubs declare SCANDIR_SORT_NONE with kind 4 (ext/standard/dir.stub.php) and a C registration with kind 1 (ext/standard/dir.c:136)');
        $declarations->kinds();
    }

    public function testTheTableKeepsANameOnlyWithOneKindInEveryRelease(): void
    {
        $releases = [];
        foreach ([['PHP_ZTS' => ValueKinds::INT], ['PHP_ZTS' => ValueKinds::BOOL], ['PHP_ZTS' => ValueKinds::BOOL]] as $index => $zts) {
            $declarations = new Declarations('php-8.' . (3 + $index) . '.0');
            $globals = [['E_ALL', ValueKinds::INT], ['PHP_EOL', ValueKinds::STRING], ['TWICE', ValueKinds::INT], ['TWICE', ValueKinds::STRING]];
            foreach ($zts as $name => $kind) {
                $globals[] = [$name, $kind];
            }
            if ($index > 0) {
                $globals[] = ['ZEND_VM_KIND', ValueKinds::STRING];
            }
            $declarations->addStub('main/main.stub.php', ['globals' => $globals, 'classes' => []]);
            if ($index === 0) {
                $declarations->addRegistration('DIRECTORY_SEPARATOR', ValueKinds::STRING, 'ext/standard/dir.c:128');
            } else {
                $declarations->addStub('ext/standard/dir.stub.php', ['globals' => [['DIRECTORY_SEPARATOR', ValueKinds::STRING]], 'classes' => []]);
            }
            $releases[] = $declarations->kinds();
        }
        self::assertSame(
            ['globals' => ['DIRECTORY_SEPARATOR' => ValueKinds::STRING, 'E_ALL' => ValueKinds::INT], 'classes' => []],
            Declarations::table($releases, ['PHP_EOL']),
            'PHP_ZTS changes kind, TWICE has two, ZEND_VM_KIND is absent from 8.3, and PHP_EOL is refused.',
        );
    }
}

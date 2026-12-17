<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\BuiltinKinds\BuiltinKindsReader;
use PhpstanContracts\Tests\Fixtures\PlatformConstants;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\BuiltinReads;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\LineBreaks;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\BodyAndContractNames;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\FullyQualifiedInAnotherNamespace;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\ImportedFromAnotherNamespace;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\ImportedUnderAnotherName;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\QualifiedName;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\RelativeName;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\PhpDocTypes;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\SystemChecks;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Systems;
use PhpstanContracts\Tests\Fixtures\PlatformShadowing\ShadowedEol;
use PhpstanContracts\Tests\Fixtures\Shadowing\PlatformInArray;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * The constants whose value depends on the system, read in initializers, method bodies, contracts and PHPDoc
 * types: each method is proven for each system of contracts.platforms with that system's value, and a
 * verdict that differs between systems names them. The expectations are the same on every system that runs
 * the tests.
 */
final class PlatformRuleTest extends RuleFixtureTestCase
{
    private const NOT_THE_BUILT_IN = 'PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \PHP_EOL to read the built-in constant.';

    private const PASS_IT_IN = 'Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.';

    private const DIFFERS = 'Its value can differ between PHP versions, systems or installations. Read it where the code runs and pass it in as a parameter, or compare with the constant outside the verified method.';

    public function testInitializersReadTheValueOfEachSystem(): void
    {
        $this->assertOutcomes([
            PlatformConstants::class => [
                'separator' => [],
                'root' => [],
                'rootOfAUnixSystem' => ["contracts.ensuresViolated: Postcondition #[Ensures('\$result === \"/tmp\"')] can be violated. Counterexample on Windows: no parameters => \$result = '\\\\tmp' (return at line 36). It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false."],
                'listSeparator' => [],
                'extension' => [],
                'labelOfLinux' => [],
                'entriesOfTheTable' => ["contracts.ensuresViolated: Postcondition #[Ensures('\$result === 2')] can be violated. Counterexample on Linux: no parameters => \$result = 1 (return at line 60). It is proven on macOS and Windows. If the code never runs on Linux, set contracts.platforms.linux to false."],
                'caseOfTheSeparator' => [],
                'valueOfACase' => [],
                'lineFeed' => ['contracts.unsupported: Not verified on Linux and macOS: Newline::tryFrom() is not supported: Enum PhpstanContracts\Tests\Fixtures\PlatformConstants\Newline evaluates all its cases and constants when one is read, and its case Lf is refused: it has the same value as case Eol, so PHP throws an Error when it evaluates the enum. Give each case its own value. If the code never runs on Linux and macOS, set contracts.platforms.linux and contracts.platforms.macos to false.'],
                'constantNextToAMisfitOnWindows' => ['contracts.unsupported: Not verified on Windows: PHP compiles the whole file that declares PhpstanContracts\Tests\Fixtures\PlatformConstants\WindowsOnlyType when it loads that class, and part of that file is refused: Constant PhpstanContracts\Tests\Fixtures\PlatformConstants\WindowsOnlyType::W is declared int but its value is \'a\': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling. Fix the declared type or the value. If the code never runs on Windows, set contracts.platforms.windows to false.'],
            ],
        ]);
    }

    /**
     * A name that ends in PHP_EOL but that PHP reads in a namespace only is never given a system's value:
     * PHP throws an Error for it, so it is refused on every system at once, with no counterexample.
     */
    public function testANameOfAnotherNamespaceIsRefusedOnEverySystem(): void
    {
        $this->assertOutcomes([
            FullyQualifiedInAnotherNamespace::class => ['readsTheLineBreak' => ['contracts.unsupported: The initializer of PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\FullyQualifiedInAnotherNamespace::X reads the constant Nope\PHP_EOL, which is not the built-in constant PHP_EOL: ' . self::NOT_THE_BUILT_IN]],
            QualifiedName::class => ['readsTheLineBreak' => ['contracts.unsupported: The initializer of PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\QualifiedName::X reads the constant PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\Nope\PHP_EOL, which is not the built-in constant PHP_EOL: ' . self::NOT_THE_BUILT_IN]],
            RelativeName::class => ['readsTheLineBreak' => ['contracts.unsupported: The initializer of PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\RelativeName::X reads the constant PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\PHP_EOL, which is not the built-in constant PHP_EOL: ' . self::NOT_THE_BUILT_IN]],
            ImportedFromAnotherNamespace::class => ['readsTheLineBreak' => ['contracts.unsupported: The initializer of PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\ImportedFromAnotherNamespace::X reads the constant Other\PHP_EOL, which is not the built-in constant PHP_EOL: ' . self::NOT_THE_BUILT_IN]],
            ImportedUnderAnotherName::class => ['readsTheLineBreak' => []],
        ]);
    }

    public function testAnUnqualifiedNameThatTheNamespaceDeclaresReadsThatConstant(): void
    {
        $this->assertOutcomes([
            ShadowedEol::class => [
                'readsTheConstantOfTheNamespace' => ['contracts.unsupported: The initializer of PhpstanContracts\Tests\Fixtures\PlatformShadowing\ShadowedEol::SHADOWED reads PhpstanContracts\Tests\Fixtures\PlatformShadowing\PHP_EOL, which PHP reads instead of the built-in constant. Write \PHP_EOL.'],
                'readsTheBuiltInConstant' => [],
                'readsTheConstantOfTheNamespaceInABody' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\PlatformShadowing\PHP_EOL is not part of the verified subset: PHP reads it instead of the built-in constant. Write \PHP_EOL to read the built-in constant.'],
                'readsTheBuiltInConstantInABody' => [],
                // PHP_OS has no built-in counterpart a body could read, so the constant of the namespace is
                // refused as the user constant it is.
                'readsTheSystemNameOfTheNamespaceInABody' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\PlatformShadowing\PHP_OS is not part of the verified subset: it is a global constant, and PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.'],
            ],
        ]);
    }

    /**
     * The running example: "\n" on Linux and macOS, "\r\n" on Windows. A contract that holds on some systems
     * only is refuted with a counterexample that names the systems where it fails.
     */
    public function testABodyReadsTheLineBreakOfEachSystem(): void
    {
        $this->assertOutcomes([
            LineBreaks::class => [
                'appendsALineBreak' => [],
                'appendsOneByte' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === strlen(\$line) + 1')] can be violated. Counterexample on Windows: \$line = '' => \$result = \"\\x0D\\x0A\" (return at line 21). It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false."],
                // It fails everywhere, so there is no system to turn off and no hint.
                'endsAWord' => ["contracts.ensuresViolated: Postcondition #[Ensures('strlen(\$result) === 1')] can be violated. Counterexample on Linux and macOS: no parameters => \$result = \"ab\\x0A\" (return at line 27). Counterexample on Windows: no parameters => \$result = \"ab\\x0D\\x0A\" (return at line 27)."],
                'fullyQualified' => [],
            ],
        ]);
    }

    public function testConditionsOnTheFamilyOfTheSystem(): void
    {
        $this->assertOutcomes([
            Systems::class => [
                'isNotMacos' => ["contracts.ensuresViolated: Postcondition #[Ensures('\$result === true')] can be violated. Counterexample on macOS: no parameters => \$result = false (return at line 16). It is proven on Linux and Windows. If the code never runs on macOS, set contracts.platforms.macos to false."],
                'isAKnownSystem' => [],
                // The precondition is false on macOS, so the method is proven for Linux and Windows only ...
                'neverCalledOnMacos' => [],
                // ... and a caller is refuted on macOS, where it cannot satisfy it.
                'callsTheMethodThatMacosExcludes' => ["contracts.requiresViolated: The call to PhpstanContracts\\Tests\\Fixtures\\PlatformConstants\\Systems::neverCalledOnMacos() can violate its precondition #[Requires('PHP_OS_FAMILY !== \"Darwin\"')]. Counterexample on macOS: no parameters. It is proven on Linux and Windows. If the code never runs on macOS, set contracts.platforms.macos to false."],
                'takesAOneByteLineBreak' => ["contracts.contradictoryRequires: The preconditions are contradictory on Windows: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on Windows. If the method must not be called on Windows, state it with #[Requires('PHP_OS_FAMILY !== \"Windows\"')]. If the code never runs on Windows, set contracts.platforms.windows to false."],
                'onTwoSystemsAtOnce' => ["contracts.contradictoryRequires: The preconditions exclude every system the proofs cover: #[Requires('PHP_OS_FAMILY === \"Linux\"')] is false on macOS and Windows; #[Requires('PHP_OS_FAMILY === \"Windows\"')] is false on Linux and macOS, so no call can satisfy them. No system satisfies these preconditions together. Remove the #[Requires] that does not hold where the code runs."],
            ],
        ]);
    }

    /**
     * A match over PHP_OS_FAMILY with an arm for each of the three systems is complete on each of them, and
     * one without an arm for macOS can throw there only. A caller that repeats the precondition that excludes
     * macOS needs no proof for macOS.
     */
    public function testAMatchOverTheFamilyOfTheSystemAndACallerThatExcludesTheSameSystem(): void
    {
        $this->assertOutcomes([
            SystemChecks::class => [
                'matchesEverySystem' => [],
                'forgetsMacos' => ['contracts.unhandledMatch: This match expression can throw UnhandledMatchError. Counterexample on macOS: no parameters. It is proven on Linux and Windows. If the code never runs on macOS, set contracts.platforms.macos to false.'],
                'callsItWhereMacosIsExcluded' => [],
            ],
        ]);
    }

    /**
     * In a namespace that declares its own in_array(), a precondition that calls it says nothing about the
     * system: it excludes none, and is translated, and refused, as that call is.
     */
    public function testAPreconditionThatCallsAFunctionOfTheNamespaceExcludesNoSystem(): void
    {
        $this->assertOutcomes([
            PlatformInArray::class => [
                'callsTheFunctionOfTheNamespace' => ['contracts.unsupported: Call to PhpstanContracts\Tests\Fixtures\Shadowing\in_array() is not part of the verified subset'],
                'callsTheBuiltInFunction' => [],
            ],
        ]);
    }

    /**
     * PHPStan reads a PHPDoc type that reads such a constant as the union of the values of every system. The
     * method assumes that union for an input, so it is proven for each system, and must return a value of the
     * union PHPStan declares.
     */
    public function testPhpDocTypesThatReadTheConstantsHoldOnEverySystem(): void
    {
        $this->assertOutcomes([
            PhpDocTypes::class => [
                'takesTheSeparator' => [],
                'returnsTheSeparator' => [],
                // The body reads no value of the system: one proof, reported as for any method.
                'returnsASlashOrAnotherString' => ["contracts.returnType: The returned value can violate the declared return type `'/'|'\\\\'`. Counterexample: \$b = false => \$result = 'x' (return at line 38)."],
                'returnsTheSeparatorOrAnotherString' => ["contracts.returnType: The returned value can violate the declared return type `'/'|'\\\\'`. Counterexample on Linux and macOS: \$b = false => \$result = 'x' (return at line 45). Counterexample on Windows: \$b = false => \$result = 'x' (return at line 45)."],
                'returnsABackslash' => [],
                'takesAValueOfTheEnum' => [],
                'takesAKeyOfTheTable' => [],
                'takesALineBreak' => [],
                'takesASeparatorThatDependsOnTheSystem' => [],
                'takesTheTable' => ['contracts.unsupported: Type array{Windows?: 1, BSD?: 1, Darwin?: 1, Solaris?: 1, Linux?: 1, Unknown?: 1, x: 2} is not supported: the optional key Windows may be missing, which is not modelled. Make the key required, with a nullable value if it can be absent.'],
                'takesAKeyThatPhpstanOrdersOtherwise' => ["contracts.unsupported: reads PhpstanContracts\\Tests\\Fixtures\\PlatformConstants\\PhpDocTypes::T5, and PHPStan's reading of it, array{'/': 2, '\\'?: 1}, does not include ['\\\\' => 1, '/' => 2], the value PHP gives it. Write the PHPDoc type itself with literals that cover the value on every system the code runs on (for key-of<> and value-of<>, list the keys or the values of every system)."],
                'takesAKeyWrittenWithLiterals' => [],
            ],
        ]);
    }

    /**
     * PHPStan orders the keys of T5 otherwise than PHP does on Windows: the type is refused there only, and
     * since writing it with literals fixes it on every system, the message gives no hint to turn one off.
     */
    public function testAPhpDocTypeThatPhpstanReadsOtherwiseOnOneSystemIsRefusedThereWithoutAHint(): void
    {
        $diagnostics = $this->diagnose([PhpDocTypes::class])[PhpDocTypes::class]['takesAKeyThatPhpstanOrdersOtherwise'] ?? [];

        self::assertCount(1, $diagnostics);
        self::assertStringStartsWith('Not verified on Windows: The PHPDoc type in ', $diagnostics[0]->message);
        self::assertStringNotContainsString('contracts.platforms', $diagnostics[0]->message);
    }

    public function testBuiltInConstantsThatABodyCannotReadDirectly(): void
    {
        $this->assertOutcomes([
            BuiltinReads::class => [
                'nameOfTheSystemOfTheBuild' => ["contracts.unsupported: Constant PHP_OS is not part of the verified subset: it is the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."],
                'howPhpIsStarted' => ['contracts.unsupported: Constant PHP_SAPI is not part of the verified subset: it depends on how PHP is started (from the command line, by PHP-FPM, by a web server module), not on the system. ' . self::PASS_IT_IN],
                'versionOfPhp' => ['contracts.unsupported: Constant PHP_VERSION is not part of the verified subset: it depends on the PHP version that runs the code, and the extension does not tell PHP versions apart. ' . self::PASS_IT_IN],
                'directoryOfTheBinaries' => ['contracts.unsupported: Constant PHP_BINDIR is not part of the verified subset: it depends on how PHP was built and installed on the machine that runs the code. ' . self::PASS_IT_IN],
                'anotherConstantOfPhp' => ['contracts.unsupported: Constant E_ERROR is not part of the verified subset (supported in a verified method and its contracts: true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, NAN, INF, and PHP_EOL, DIRECTORY_SEPARATOR, PATH_SEPARATOR, PHP_OS_FAMILY and PHP_SHLIB_SUFFIX, which are proven for each system of contracts.platforms; PHP_INT_SIZE, PHP_FLOAT_DIG and the M_* math constants through a class constant). ' . self::DIFFERS],
                'anotherConstantOfPhpInAnInitializer' => ['contracts.unsupported: The initializer of PhpstanContracts\Tests\Fixtures\PlatformConstants\ErrorLevel::ERROR reads the constant E_ERROR, which is not part of the verified subset (supported: true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_SIZE, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, PHP_FLOAT_DIG, NAN, INF, the M_* math constants, and PHP_EOL, DIRECTORY_SEPARATOR, PATH_SEPARATOR, PHP_OS_FAMILY and PHP_SHLIB_SUFFIX, which are proven for each system of contracts.platforms). ' . self::DIFFERS],
                'pi' => ['contracts.unsupported: Constant M_PI can be read in a verified method or a contract only through a class constant. Declare private const PI = M_PI; and read self::PI.'],
                'intSize' => ['contracts.unsupported: Constant PHP_INT_SIZE can be read in a verified method or a contract only through a class constant. Declare private const INT_SIZE = PHP_INT_SIZE; and read self::INT_SIZE.'],
                // 1_PI cannot be a constant name, so the advice keeps the full name.
                'oneOverPi' => ['contracts.unsupported: Constant M_1_PI can be read in a verified method or a contract only through a class constant. Declare private const M_1_PI = M_1_PI; and read self::M_1_PI.'],
                'belowPi' => ['contracts.unsupported: Constant M_PI can be read in a verified method or a contract only through a class constant. Declare private const PI = M_PI; and read self::PI.'],
                'piThroughAClassConstant' => [],
                'belowPiThroughAClassConstant' => [],
                'intSizeThroughAClassConstant' => [],
                'oneOverPiThroughAClassConstant' => [],
                'globalConstantOfTheProject' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\SEVEN is not part of the verified subset: it is a global constant, and PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.'],
            ],
        ]);
    }

    /**
     * Only a name that PHP reads as the built-in constant gets a system's value, in a body and in a contract
     * string alike. A contract string sees no import, so namespace\PHP_EOL there is the namespace's constant.
     */
    public function testNamesInABodyAndInAContract(): void
    {
        $this->assertOutcomes([
            BodyAndContractNames::class => [
                'readsAnotherNamespace' => ['contracts.unsupported: Constant Nope\PHP_EOL is not part of the verified subset: it is not the built-in constant PHP_EOL. ' . self::NOT_THE_BUILT_IN],
                'readsTheImport' => [],
                'comparesWithARelativeName' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\PHP_EOL is not part of the verified subset: it is not the built-in constant PHP_EOL. ' . self::NOT_THE_BUILT_IN],
                // Refused on every system at once: the relative name is not a condition on the system.
                'excludesWithARelativeName' => ['contracts.unsupported: Constant PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\PHP_OS_FAMILY is not part of the verified subset: it is not the built-in constant PHP_OS_FAMILY. PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \PHP_OS_FAMILY to read the built-in constant.'],
                'excludesWithTheFullyQualifiedName' => [],
            ],
        ]);
    }

    /**
     * PHP_ZTS is an int on PHP 8.3 and a bool from 8.4: a typed constant that reads it is refused on every
     * PHP that runs the analysis, with the reason of its family.
     */
    public function testABuildConstantInATypedConstantIsRefused(): void
    {
        $this->assertOutcomes([
            BuiltinKindsReader::class => [
                'constantNextToABuildConstant' => ['contracts.unsupported: reads PHP_ZTS, which depends on how PHP was built and installed on the machine that runs the code. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.'],
                'constantNextToBuiltInConstantsOfOneKind' => [],
            ],
        ]);
    }

    /**
     * A line break written inside a string would be "\r\n" or "\n" depending on how the file was checked out,
     * and so would the verdict of a comparison with PHP_EOL: the fixtures write it as an escape.
     */
    public function testTheFixturesHoldNoLineBreakInsideAString(): void
    {
        $files = [
            ...(glob(__DIR__ . '/../Fixtures/PlatformConstants/*.php') ?: []),
            ...(glob(__DIR__ . '/../Fixtures/PlatformConstants/*/*.php') ?: []),
            ...(glob(__DIR__ . '/../Fixtures/PlatformShadowing/*.php') ?: []),
            __DIR__ . '/../Fixtures/PlatformConstants.php',
        ];
        self::assertGreaterThan(10, count($files));
        foreach ($files as $file) {
            foreach (\PhpToken::tokenize((string) file_get_contents($file)) as $token) {
                self::assertNotSame(T_START_HEREDOC, $token->id, sprintf('%s, line %d: a heredoc holds line breaks', $file, $token->line));
                if (in_array($token->id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    self::assertDoesNotMatchRegularExpression('/[\r\n]/', $token->text, sprintf('%s, line %d', $file, $token->line));
                }
            }
        }
    }
}

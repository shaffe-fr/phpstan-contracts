<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\BuiltinKinds\BuiltinKindsReader;
use PhpstanContracts\Tests\Fixtures\PlatformConstants;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\FullyQualifiedInAnotherNamespace;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\ImportedFromAnotherNamespace;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\ImportedUnderAnotherName;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\QualifiedName;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\Names\RelativeName;
use PhpstanContracts\Tests\Fixtures\PlatformShadowing\ShadowedEol;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * The constants whose value depends on the system, read in initializers: each method is proven for each
 * system of contracts.platforms with that system's value, and a verdict that differs between systems names
 * them. The expectations are the same on every system that runs the tests.
 */
final class PlatformRuleTest extends RuleFixtureTestCase
{
    private const NOT_THE_BUILT_IN = 'PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \PHP_EOL to read the built-in constant.';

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

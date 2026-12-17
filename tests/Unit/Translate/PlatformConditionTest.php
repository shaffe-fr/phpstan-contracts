<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use Closure;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PhpstanContracts\Translate\GlobalNames;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformCondition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which #[Requires] clauses are conditions on the platform, and their truth on each platform. Clauses come
 * as a contract string arrives, unresolved. The closures read names with GlobalNames and a fixed set of
 * names the namespace declares, so the test needs no reflection; the closures of PlatformProofs are covered
 * by PlatformProofsTest.
 */
final class PlatformConditionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, array{?bool, ?bool, ?bool}}>
     */
    public static function conditions(): iterable
    {
        // The truth on Linux, macOS and Windows.
        yield '=== on the family' => ['PHP_OS_FAMILY === "Linux"', 'N', [true, false, false]];
        yield '!== on the family' => ['PHP_OS_FAMILY !== "Darwin"', 'N', [true, false, true]];
        yield 'single-quoted literal first' => ["'Windows' === PHP_OS_FAMILY", 'N', [false, false, true]];
        yield 'line break' => ['PHP_EOL === "\n"', 'N', [true, true, false]];
        yield 'directory separator' => ["DIRECTORY_SEPARATOR === '\\\\'", 'N', [false, false, true]];
        yield 'path separator' => ['PATH_SEPARATOR !== ";"', 'N', [true, true, false]];
        yield 'library suffix' => ['PHP_SHLIB_SUFFIX === "so"', 'N', [true, true, false]];
        yield 'two constants compared' => ['PHP_EOL === DIRECTORY_SEPARATOR', 'N', [false, false, false]];
        yield '&&' => ['PHP_OS_FAMILY !== "Darwin" && PHP_EOL === "\n"', 'N', [true, false, false]];
        yield '||' => ['PHP_OS_FAMILY === "Linux" || PHP_OS_FAMILY === "Windows"', 'N', [true, false, true]];
        yield 'and' => ['PHP_OS_FAMILY !== "Darwin" and PHP_OS_FAMILY !== "Windows"', 'N', [true, false, false]];
        yield 'or' => ['PHP_OS_FAMILY === "Darwin" or PHP_OS_FAMILY === "Windows"', 'N', [false, true, true]];
        yield '!' => ['!(PHP_OS_FAMILY === "Windows")', 'N', [true, true, false]];
        yield 'nested' => ['!(PHP_OS_FAMILY === "Linux" || PHP_OS_FAMILY === "Darwin") && PHP_EOL !== "\n"', 'N', [false, false, true]];
        yield 'boolean compared' => ['(PHP_OS_FAMILY === "Linux") === false', 'N', [false, true, true]];
        yield 'keyword true' => ['true && PHP_OS_FAMILY === "Linux"', 'N', [true, false, false]];
        yield 'in_array' => ['in_array(PHP_OS_FAMILY, ["Linux", "Darwin"], true)', 'N', [true, true, false]];
        yield 'in_array, empty list' => ['in_array(PHP_OS_FAMILY, [], true)', 'N', [false, false, false]];
        yield 'in_array, long array syntax' => ['in_array(PHP_OS_FAMILY, array("Windows"), true)', 'N', [false, false, true]];
        yield '! in_array' => ['!in_array(PHP_OS_FAMILY, ["Darwin"], true)', 'N', [true, false, true]];

        // Not a platform condition: translated as usual.
        yield 'no constant' => ['"Linux" === "Linux"', 'N', [null, null, null]];
        yield 'a keyword alone' => ['true', 'N', [null, null, null]];
        yield 'a parameter' => ['PHP_OS_FAMILY === "Linux" && $x > 0', 'N', [null, null, null]];
        yield 'a parameter, false on the left' => ['PHP_OS_FAMILY === "Plan9" && $x > 0', 'N', [null, null, null]];
        yield 'a string, not a boolean' => ['PHP_OS_FAMILY', 'N', [null, null, null]];
        yield 'a string under !' => ['!PHP_OS_FAMILY', 'N', [null, null, null]];
        yield 'a string under &&' => ['PHP_OS_FAMILY && true', 'N', [null, null, null]];
        yield 'a string compared with a boolean' => ['PHP_OS_FAMILY === true', 'N', [null, null, null]];
        yield 'loose comparison' => ['PHP_OS_FAMILY == "Linux"', 'N', [null, null, null]];
        yield 'a refused constant' => ['PHP_OS === "Linux"', 'N', [null, null, null]];
        yield 'a constant that is not modelled' => ['PHP_INT_SIZE === 8', 'N', [null, null, null]];
        yield 'null' => ['PHP_OS_FAMILY !== null', 'N', [null, null, null]];
        yield 'a heredoc' => ["PHP_OS_FAMILY === <<<EOT\nLinux\nEOT", 'N', [null, null, null]];
        yield 'an interpolated string' => ['PHP_OS_FAMILY === "{$x}"', 'N', [null, null, null]];
        yield 'a class constant' => ['self::FAMILY === "Linux"', 'N', [null, null, null]];
        yield 'another function' => ['strlen(PHP_OS_FAMILY) === 5', 'N', [null, null, null]];

        // Names PHP reads in the namespace, never the global constant (E33, E35).
        yield 'fully qualified in another namespace' => ['\Nope\PHP_OS_FAMILY !== "Darwin"', 'N', [null, null, null]];
        yield 'qualified' => ['Nope\PHP_OS_FAMILY !== "Darwin"', 'N', [null, null, null]];
        yield 'relative, in a namespace' => ['namespace\PHP_OS_FAMILY !== "Darwin"', 'N', [null, null, null]];
        yield 'relative, global namespace' => ['namespace\PHP_OS_FAMILY !== "Darwin"', null, [true, false, true]];
        yield 'fully qualified' => ['\PHP_OS_FAMILY !== "Darwin"', 'N', [true, false, true]];
        yield 'shadowed by the namespace' => ['PHP_OS_FAMILY !== "Darwin"', 'Shadowing', [null, null, null]];
        yield 'fully qualified, in the shadowing namespace' => ['\PHP_OS_FAMILY !== "Darwin"', 'Shadowing', [true, false, true]];
        yield 'shadowed, global namespace' => ['PHP_OS_FAMILY !== "Darwin"', '', [true, false, true]];

        // Functions: only a name PHP reads as the global in_array() (E36).
        yield 'in_array, relative in a namespace' => ['namespace\in_array(PHP_OS_FAMILY, ["Linux"], true)', 'N', [null, null, null]];
        yield 'in_array, in another namespace' => ['\Nope\in_array(PHP_OS_FAMILY, ["Linux"], true)', 'N', [null, null, null]];
        yield 'in_array, qualified' => ['Nope\in_array(PHP_OS_FAMILY, ["Linux"], true)', 'N', [null, null, null]];
        yield 'in_array, fully qualified' => ['\in_array(PHP_OS_FAMILY, ["Linux"], true)', 'N', [true, false, false]];
        yield 'in_array, upper case' => ['IN_ARRAY(PHP_OS_FAMILY, ["Linux"], true)', 'N', [true, false, false]];
        yield 'in_array, shadowed by the namespace' => ['in_array(PHP_OS_FAMILY, ["Linux"], true)', 'Shadowing', [null, null, null]];
        yield 'in_array, not strict' => ['in_array(PHP_OS_FAMILY, ["Linux"], false)', 'N', [null, null, null]];
        yield 'in_array, two arguments' => ['in_array(PHP_OS_FAMILY, ["Linux"])', 'N', [null, null, null]];
        yield 'in_array, named argument' => ['in_array(PHP_OS_FAMILY, ["Linux"], strict: true)', 'N', [null, null, null]];
        yield 'in_array, unpacked' => ['in_array(PHP_OS_FAMILY, ...["Linux"])', 'N', [null, null, null]];
        yield 'in_array, unpacked list' => ['in_array(PHP_OS_FAMILY, [...["Linux"]], true)', 'N', [null, null, null]];
        yield 'in_array, keyed list' => ['in_array(PHP_OS_FAMILY, ["a" => "Linux"], true)', 'N', [null, null, null]];
        yield 'in_array, list of a constant' => ['in_array(PHP_OS_FAMILY, [PHP_OS_FAMILY], true)', 'N', [null, null, null]];
        yield 'in_array, needle is a literal' => ['in_array("Linux", ["Linux"], true)', 'N', [null, null, null]];
        yield 'in_array, relative true in a namespace' => ['in_array(PHP_OS_FAMILY, ["Linux"], namespace\true)', 'N', [null, null, null]];

        // Keywords: only a name PHP reads as the keyword (E36).
        yield 'relative false in a namespace' => ['namespace\false || PHP_OS_FAMILY !== "Darwin"', 'N', [null, null, null]];
        yield 'qualified true' => ['Sub\true && PHP_OS_FAMILY === "Linux"', 'N', [null, null, null]];
        yield 'fully qualified false' => ['\false || PHP_OS_FAMILY !== "Darwin"', 'N', [true, false, true]];
        yield 'upper-case false' => ['FALSE || PHP_OS_FAMILY !== "Darwin"', 'N', [true, false, true]];
        yield 'relative false, global namespace' => ['namespace\false || PHP_OS_FAMILY !== "Darwin"', null, [true, false, true]];
    }

    /**
     * @param array{?bool, ?bool, ?bool} $expected
     */
    #[DataProvider('conditions')]
    public function testTheTruthOnEachPlatformIsPhps(string $clause, ?string $namespace, array $expected): void
    {
        [$keyword, $constant, $function] = self::readers($namespace);
        $actual = array_map(
            static fn (Platform $platform): ?bool => PlatformCondition::truthOn(self::parse($clause), $platform, $keyword, $constant, $function),
            Platform::cases(),
        );

        self::assertSame($expected, $actual);
    }

    /**
     * The readers of names that PlatformProofs builds from GlobalNames, with the names the namespace
     * `Shadowing` declares in place of a reflection lookup.
     *
     * @return array{Closure(Name): ?string, Closure(Name): ?string, Closure(Name): ?string}
     */
    private static function readers(?string $namespace): array
    {
        $declaredConstants = ['Shadowing\PHP_OS_FAMILY'];
        $declaredFunctions = ['shadowing\in_array'];
        $shadowed = static function (Name $name, array $declared, bool $caseInsensitive) use ($namespace): bool {
            $candidate = GlobalNames::shadowCandidate($name, $namespace);

            return $candidate !== null && in_array($caseInsensitive ? strtolower($candidate) : $candidate, $declared, true);
        };

        return [
            static fn (Name $name): ?string => GlobalNames::keyword($name, $namespace),
            static fn (Name $name): ?string => $shadowed($name, $declaredConstants, false) ? null : GlobalNames::globalName($name, $namespace),
            static function (Name $name) use ($namespace, $shadowed, $declaredFunctions): ?string {
                $global = GlobalNames::globalName($name, $namespace);

                return $global === null || $shadowed($name, $declaredFunctions, true) ? null : strtolower($global);
            },
        ];
    }

    private static function parse(string $clause): Expr
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $clause . ';');
        $statement = $statements[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        return $statement->expr;
    }
}

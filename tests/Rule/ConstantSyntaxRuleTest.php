<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\ConstantSyntax;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use ReflectionClass;

/**
 * A read of a class is refused when its file holds a constant expression or a declare statement that
 * PHP's compiler rejects, whether PHPStan analyses that file or only finds it through the autoloader,
 * where it reports nothing.
 * PHPStan parses as PHP 8.5 here, as for a project on PHP 8.5, so that the pipe operator parses; the
 * analysed files are never loaded, since PHP would stop on them.
 */
final class ConstantSyntaxRuleTest extends RuleFixtureTestCase
{
    private const WRAP = 'contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\';

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [...parent::getAdditionalConfigFiles(), __DIR__ . '/../config/php85.neon'];
    }

    public function testAConstantExpressionPhpRejectsFailsTheFileOfTheReadClass(): void
    {
        $expectations = [
            'emptyDimInAScannedFile' => [self::WRAP . 'ConstantEvaluation\\CeSyntaxDim when it loads that class, and part of that file is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeSyntaxDimOther::B uses [] to read an element, which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. Write the key of the element.'],
            'parentClassWithoutAParentInAScannedFile' => [self::WRAP . 'ConstantEvaluation\\CeSyntaxParent when it loads that class, and part of that file is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeSyntaxParentIface::B uses parent::class where there is no parent class, which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. Write the class name.'],
            'pipeInAScannedFile' => [self::WRAP . 'ConstantEvaluation\\CeSyntaxPipe when it loads that class, and part of that file is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeSyntaxPipe::B uses the operator |>, which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. Write the value with the operators listed in Class constants.'],
            'unpackedAttributeArgumentInAScannedFile' => [self::WRAP . 'ConstantEvaluation\\CeSyntaxArguments when it loads that class, and part of that file is refused: The attribute PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeSyntaxTag on line 12 uses an argument unpacked with ..., which PHP does not accept in a constant expression, so PHP stops the whole file when it compiles it. Write each argument.'],
            'strictTypesAfterTheNamespaceInAScannedFile' => [self::WRAP . 'ConstantEvaluation\\CeSyntaxDeclare when it loads that class, and part of that file is refused: The declare(strict_types) on line 5 is not among the statements that open the file, outside any namespace, has a block, or has another value than the literal 0 or 1, so PHP stops the whole file when it compiles it. Write declare(strict_types=1); as the first statement of the file.'],
            'emptyDimInAnAnalysedFile' => [self::WRAP . 'ConstantSyntaxAnalysed when it loads that class, and part of that file is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantSyntaxAnalysedIface::B uses [] to read an element'],
            'parentClassWithoutAParentInAnAnalysedFile' => [self::WRAP . 'ConstantSyntaxAnalysedParent when it loads that class, and part of that file is refused: The default value of parameter $p on line 12 uses parent::class where there is no parent class'],
            'pipeInAnAnalysedFile' => [self::WRAP . 'ConstantSyntaxAnalysedPipe when it loads that class, and part of that file is refused: The attribute argument on line 12 uses the operator |>'],
            'parentClassWithAParentAndInATrait' => [],
            'readWithADim' => [],
            // PHP gives CeSyntaxDroppedOther::B === 1: it drops the branch of ?: while it compiles the file.
            'parentClassInABranchPhpDrops' => [self::WRAP . 'ConstantEvaluation\\CeSyntaxDropped when it loads that class, and part of that file is refused: The initializer of PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation\\CeSyntaxDroppedOther::B uses parent::class where there is no parent class, which PHP does not accept in a constant expression, in a branch of a ternary, ?: or ??: PHP drops that branch while it compiles the file when it can compute the condition, and stops the whole file otherwise, which the extension does not model. Write the class name.'],
        ];
        $verified = (string) (new ReflectionClass(ConstantSyntax::class))->getFileName();
        $analysed = array_map(static fn (string $name): string => __DIR__ . '/../Fixtures/' . $name . '.php', ['ConstantSyntaxAnalysed', 'ConstantSyntaxAnalysedParent', 'ConstantSyntaxAnalysedPipe']);
        $methods = [];
        foreach ((new ReflectionClass(ConstantSyntax::class))->getMethods() as $method) {
            $methods[$method->getName()] = [(int) $method->getStartLine(), (int) $method->getEndLine()];
        }
        self::assertEqualsCanonicalizing(array_keys($methods), array_keys($expectations), 'Every method of the fixture needs an expectation.');

        $actual = array_fill_keys(array_keys($methods), []);
        foreach ($this->gatherAnalyserErrors([$verified, ...$analysed]) as $error) {
            if (str_starts_with((string) $error->getIdentifier(), 'ignore.')) {
                continue;
            }
            $where = null;
            foreach ($methods as $name => [$start, $end]) {
                if (realpath($error->getFilePath()) === realpath($verified) && ($error->getLine() ?? 0) >= $start - 1 && ($error->getLine() ?? 0) <= $end) {
                    $where = $name;
                }
            }
            self::assertNotNull($where, sprintf('An error outside the methods of the fixture: %s:%d %s', $error->getFilePath(), $error->getLine() ?? 0, $error->getMessage()));
            $actual[$where][] = $error->getIdentifier() . ': ' . $error->getMessage();
        }
        foreach ($expectations as $method => $expected) {
            self::assertCount(count($expected), $actual[$method], $method . ":\n" . implode("\n", $actual[$method]));
            foreach ($expected as $n => $fragment) {
                self::assertStringStartsWith($fragment, $actual[$method][$n], $method);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\FileCheck;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\SourceFiles;
use PhpstanContracts\Translate\ValueKinds;
use PHPStan\Testing\PHPStanTestCase;

/**
 * The file check takes the kind of a built-in constant from the table generated from php-src, so the kind is
 * the same whatever PHP runs the analysis: PHP_ZTS and PHP_DEBUG, an int on PHP 8.3 and a bool from 8.4, have
 * none.
 */
final class FileCheckKindsTest extends PHPStanTestCase
{
    /** A namespace of tests/Fixtures/GlobalConstants.php that declares its own M_PI and INF. */
    private const SHADOWING = 'PhpstanContracts\Tests\Fixtures\ConstantEvaluation\Sub';

    private FileCheck $fileCheck;

    protected function setUp(): void
    {
        parent::setUp();
        $lookups = new Lookups(self::createReflectionProvider());
        $this->fileCheck = (new ConstantEvaluator($lookups, new SourceFiles($lookups)))->fileCheck();
    }

    public function testBuildConstantsWhoseKindChangesBetweenVersionsHaveNoKind(): void
    {
        foreach (['PHP_ZTS', 'PHP_DEBUG'] as $name) {
            self::assertSame(ValueKinds::ANY, $this->global(new Name($name), null), $name);
            self::assertSame(ValueKinds::ANY, $this->global(new Name\FullyQualified($name), 'App'), '\\' . $name);
            self::assertSame(ValueKinds::ANY, $this->global(new Name($name), 'App'), $name . ' in a namespace');
        }
    }

    public function testConstantsWithOneKindInEverySupportedVersionHaveIt(): void
    {
        self::assertSame(ValueKinds::INT, $this->global(new Name('JSON_THROW_ON_ERROR'), null));
        self::assertSame(ValueKinds::INT, $this->global(new Name('JSON_THROW_ON_ERROR'), 'App'));
        self::assertSame(ValueKinds::INT, $this->global(new Name\FullyQualified('JSON_THROW_ON_ERROR'), 'App'));
        self::assertSame(ValueKinds::INT, $this->classConstant('PDO', 'ATTR_ERRMODE'));
        self::assertSame(ValueKinds::STRING, $this->classConstant('DateTime', 'ATOM'));
        self::assertSame(ValueKinds::STRING, $this->global(new Name('PHP_EOL'), null), 'A constant modelled per platform is a string on every platform.');
        self::assertSame(ValueKinds::INT, $this->global(new Name('E_ALL'), null), 'Its value depends on the PHP version, its kind does not.');
        self::assertSame(ValueKinds::BOOL | ValueKinds::INT, $this->fileCheck->kinds(
            new Expr\Ternary(new Expr\ConstFetch(new Name('true')), new Expr\ConstFetch(new Name('PCRE_JIT_SUPPORT')), new Expr\ConstFetch(new Name('E_ERROR'))),
            null,
        ));
    }

    public function testAQualifiedNameOrAPlatformValueHasNoKind(): void
    {
        self::assertSame(ValueKinds::ANY, $this->global(new Name('Nope\JSON_THROW_ON_ERROR'), 'App'));
        self::assertSame(ValueKinds::ANY, $this->global(new Name\FullyQualified('Nope\JSON_THROW_ON_ERROR'), 'App'));
        self::assertSame(ValueKinds::ANY, $this->global(new Name('PHP_OS'), null), 'A constant refused by family has no kind.');
        self::assertSame(ValueKinds::ANY, $this->global(new Name('E_STRICT'), null), 'PHP 8.4 deprecates it, so reading it differs.');
        self::assertSame(ValueKinds::ANY, $this->global(new Name('NOT_A_BUILT_IN_CONSTANT'), null));
    }

    public function testAnUnqualifiedNameThatTheNamespaceDeclaresHasNoKind(): void
    {
        self::assertSame(ValueKinds::ANY, $this->global(new Name('M_PI'), self::SHADOWING), 'PHP reads ' . self::SHADOWING . '\M_PI.');
        self::assertSame(ValueKinds::FLOAT, $this->global(new Name\FullyQualified('M_PI'), self::SHADOWING), '\M_PI is the built-in constant.');
        self::assertSame(ValueKinds::FLOAT, $this->global(new Name('M_PI'), 'App'));
        self::assertSame(ValueKinds::INT, $this->global(new Name('E_ERROR'), self::SHADOWING));
    }

    public function testAConstantOfAClassThatIsNotBuiltInHasNoKind(): void
    {
        self::assertSame(ValueKinds::ANY, $this->classConstant(self::class, 'SHADOWING'));
        self::assertSame(ValueKinds::ANY, $this->classConstant('PDO', 'NOT_A_CONSTANT'));
    }

    private function global(Name $name, ?string $namespace): int
    {
        return $this->fileCheck->kinds(new Expr\ConstFetch($name), $namespace);
    }

    private function classConstant(string $class, string $name): int
    {
        return $this->fileCheck->kinds(new Expr\ClassConstFetch(new Name\FullyQualified($class), new Identifier($name)), null);
    }
}

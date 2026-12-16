<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\ConstantNames;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;

/**
 * A read of a class is refused when its file declares a name PHP already has when it includes the file,
 * which PHP reports neither to `php -l` nor through PHPStan for a scanned file: PHP stops the file, or
 * runs the error handler, before the read.
 */
final class ConstantNamesRuleTest extends RuleFixtureTestCase
{
    private const WRAP = 'contracts.unsupported: PHP compiles the whole file that declares PhpstanContracts\\Tests\\Fixtures\\ConstantNames\\';

    public function testADeclarationOfANamePhpAlreadyHasFailsTheFileOfTheReadClass(): void
    {
        $this->assertOutcomes([
            ConstantNames::class => [
                'classNamedLikeABuiltInClass' => [self::WRAP . 'CnBuiltinClass when it loads that class, and part of that file is refused: The class Directory on line 17 has the name of the class-like Directory, which is built into PHP, so PHP stops the whole file with a fatal error when it declares it. Rename it, or declare it in a namespace.'],
                'interfaceNamedLikeABuiltInOneInAnotherCase' => [self::WRAP . 'CnBuiltinInterface when it loads that class, and part of that file is refused: The interface splobserver on line 17 has the name of the class-like SplObserver, which is built into PHP, so PHP stops the whole file with a fatal error when it declares it. Rename it, or declare it in a namespace.'],
                'classNamedLikeAClassOfAnExtension' => [self::WRAP . 'CnExtensionClass when it loads that class, and part of that file is refused: The class Collator on line 17 has the name of the class-like Collator, which is built into an extension of PHP, so PHP stops the whole file with a fatal error when it declares it where that extension is loaded. Rename it, or declare it in a namespace.'],
                'functionNamedLikeABuiltInFunction' => [self::WRAP . 'CnBuiltinFunction when it loads that class, and part of that file is refused: The function str_rot13() on line 17 has the name of the function str_rot13(), which is built into PHP, so PHP stops the whole file with a fatal error when it declares it. Rename it, or declare it in a namespace.'],
                'constantNamedLikeABuiltInConstant' => [self::WRAP . 'CnBuiltinConstant when it loads that class, and part of that file is refused: The constant SORT_NATURAL on line 17 has the name of the constant SORT_NATURAL, which is built into PHP, so PHP raises the warning "Constant SORT_NATURAL already defined" through the error handler each time it includes the file, and keeps the first value. Rename it, or declare it in a namespace.'],
                'classLikeDeclaredTwiceInTheFile' => [self::WRAP . 'CnTwiceClass when it loads that class, and part of that file is refused: The interface PhpstanContracts\\Tests\\Fixtures\\ConstantNames\\cntwiceother on line 17 is declared on line 13 of the same file already, so PHP stops the whole file with a fatal error when it declares it. Declare it once.'],
                'functionDeclaredTwiceInTheFile' => [self::WRAP . 'CnTwiceFunction when it loads that class, and part of that file is refused: The function PhpstanContracts\\Tests\\Fixtures\\ConstantNames\\CN_TWICE() on line 18 is declared on line 13 of the same file already, so PHP stops the whole file with a fatal error when it declares it. Declare it once.'],
                'constantDeclaredTwiceInTheFile' => [self::WRAP . 'CnTwiceConstant when it loads that class, and part of that file is refused: The constant phpstancontracts\\tests\\fixtures\\constantnames\\CN_TWICE on line 19 is declared on line 13 of the same file already, so PHP raises the warning "Constant phpstancontracts\\tests\\fixtures\\constantnames\\CN_TWICE already defined" through the error handler each time it includes the file, and keeps the first value. Declare it once.'],
                'constantNamedNull' => [self::WRAP . 'CnReservedConstant when it loads that class, and part of that file is refused: The constant PhpstanContracts\\Tests\\Fixtures\\ConstantNames\\null on line 13 takes the name null, which PHP reserves, so PHP stops the whole file when it compiles it. Rename the constant.'],
                'classLikeNamedLikeAReservedType' => [self::WRAP . 'CnReservedClass when it loads that class, and part of that file is refused: The interface PhpstanContracts\\Tests\\Fixtures\\ConstantNames\\Mixed on line 13 takes the name Mixed, which PHP reserves, so PHP stops the whole file when it compiles it. Rename the class-like.'],
                'builtInNamesInANamespace' => [],
            ],
        ]);
    }
}

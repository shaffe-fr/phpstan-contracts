<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxArguments;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxDeclare;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxDim;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxDropped;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxFits;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxParent;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeSyntaxPipe;

/**
 * Reads of a class whose file holds a constant expression PHP's compiler rejects, so PHP stops before
 * the read: the read class is in a scanned file (tests/Fixtures/ConstantEvaluation, found through the
 * autoloader) or in a file the test analyses (ConstantSyntaxAnalysed*.php).
 */
final class ConstantSyntax
{
    #[Ensures('$result === 1')]
    public static function emptyDimInAScannedFile(): int
    {
        return CeSyntaxDim::A;
    }

    #[Ensures('$result === 1')]
    public static function parentClassWithoutAParentInAScannedFile(): int
    {
        return CeSyntaxParent::A;
    }

    #[Ensures('$result === 1')]
    public static function pipeInAScannedFile(): int
    {
        return CeSyntaxPipe::A;
    }

    #[Ensures('$result === 1')]
    public static function unpackedAttributeArgumentInAScannedFile(): int
    {
        return CeSyntaxArguments::A;
    }

    #[Ensures('$result === 1')]
    public static function strictTypesAfterTheNamespaceInAScannedFile(): int
    {
        return CeSyntaxDeclare::A;
    }

    #[Ensures('$result === 1')]
    public static function emptyDimInAnAnalysedFile(): int
    {
        return ConstantSyntaxAnalysed::A;
    }

    #[Ensures('$result === 1')]
    public static function parentClassWithoutAParentInAnAnalysedFile(): int
    {
        return ConstantSyntaxAnalysedParent::A;
    }

    #[Ensures('$result === 1')]
    public static function pipeInAnAnalysedFile(): int
    {
        return ConstantSyntaxAnalysedPipe::A;
    }

    #[Ensures('$result === 1')]
    public static function parentClassWithAParentAndInATrait(): int
    {
        return CeSyntaxFits::A;
    }

    #[Ensures('$result === 2')]
    public static function readWithADim(): int
    {
        return CeSyntaxFits::C;
    }

    #[Ensures('$result === 1')]
    public static function parentClassInABranchPhpDrops(): int
    {
        return CeSyntaxDropped::A;
    }
}

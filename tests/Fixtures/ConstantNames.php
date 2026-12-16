<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnBuiltinClass;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnBuiltinConstant;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnBuiltinFunction;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnBuiltinInterface;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnExtensionClass;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnNamespaced;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnReservedClass;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnReservedConstant;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnTwiceClass;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnTwiceConstant;
use PhpstanContracts\Tests\Fixtures\ConstantNames\CnTwiceFunction;

/**
 * Reads of a class whose file declares a name PHP already has when it includes the file: a class-like,
 * a function or a global constant built into PHP or an extension, or declared earlier in the same file.
 * The read classes are in scanned files (tests/Fixtures/ConstantNames, found through the autoloader).
 */
final class ConstantNames
{
    #[Ensures('$result === 1')]
    public static function classNamedLikeABuiltInClass(): int
    {
        return CnBuiltinClass::A;
    }

    #[Ensures('$result === 1')]
    public static function interfaceNamedLikeABuiltInOneInAnotherCase(): int
    {
        return CnBuiltinInterface::A;
    }

    #[Ensures('$result === 1')]
    public static function classNamedLikeAClassOfAnExtension(): int
    {
        return CnExtensionClass::A;
    }

    #[Ensures('$result === 1')]
    public static function functionNamedLikeABuiltInFunction(): int
    {
        return CnBuiltinFunction::A;
    }

    #[Ensures('$result === 1')]
    public static function constantNamedLikeABuiltInConstant(): int
    {
        return CnBuiltinConstant::A;
    }

    #[Ensures('$result === 1')]
    public static function classLikeDeclaredTwiceInTheFile(): int
    {
        return CnTwiceClass::A;
    }

    #[Ensures('$result === 1')]
    public static function functionDeclaredTwiceInTheFile(): int
    {
        return CnTwiceFunction::A;
    }

    #[Ensures('$result === 1')]
    public static function constantDeclaredTwiceInTheFile(): int
    {
        return CnTwiceConstant::A;
    }

    #[Ensures('$result === 1')]
    public static function constantNamedNull(): int
    {
        return CnReservedConstant::A;
    }

    #[Ensures('$result === 1')]
    public static function classLikeNamedLikeAReservedType(): int
    {
        return CnReservedClass::A;
    }

    #[Ensures('$result === 1')]
    public static function builtInNamesInANamespace(): int
    {
        return CnNamespaced::A;
    }
}

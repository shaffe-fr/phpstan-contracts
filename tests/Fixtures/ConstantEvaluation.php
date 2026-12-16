<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeAmbiguous;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeBc;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeBcPlus;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeBig;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeBody;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeBuiltins;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeCaseNamed;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeCaseNamedTwo;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeCollision;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeConcatOperand;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeCycleA;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeCycleB;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeDiamond;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeEi;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeEscape;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeForward;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeGlobal;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeIk;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeImported;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeImportedBuiltin;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeInheritedVsInterface;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeLiteral;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeLz;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeM;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeNameInUse;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeNan;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeNoCases;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeOperand;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CePr;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeQualifiedCase;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeQualifiedDeclared;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeQualifiedGlobal;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeQualifiedUndefined;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeReservedImport;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeScopedBreaks;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeScopedFits;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTables;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTb;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTopThrow;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTraitConflict;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTwoUsersA;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTwoUsersB;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeUPlus;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeV;
use PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeW;

/** A data class whose typed constant does not fit: `new` evaluates it and throws a TypeError. */
final readonly class CeD2
{
    public const int B = CeV::STR;

    public function __construct(public int $x)
    {
    }
}

enum CeLocal: int
{
    case A = 1;
}

/**
 * Constants evaluated by the extension as PHP evaluates them: the round-8 family (a float-typed constant
 * written as an int, read inside other initializers), and the files PHP compiles and includes for a read.
 * Each class read here is in tests/Fixtures/ConstantEvaluation, one file per class unless stated.
 */
final class ConstantEvaluation
{
    // PHP stores 5.0 in CeW::F, so the table holds 5.0 and === 5 is false.
    #[Ensures('$result === 5')]
    public static function tableReadIsRefuted(): int|float
    {
        return CeTb::T['a'];
    }

    #[Ensures('$result === 5')]
    public static function listReadIsRefuted(): int|float
    {
        return CeTb::L[0];
    }

    #[Ensures('$result === true')]
    public static function identityInAnInitializerIsRefuted(): bool
    {
        return CeBc::B;
    }

    // 5.0 + 1 is the float 6.0, which an int constant rejects with a TypeError.
    #[Pure]
    public static function typedSumIsRefused(): int
    {
        return CeBcPlus::PLUS;
    }

    // Case B is 5.0 in an int enum: TypeError when PHP evaluates the enum.
    #[Ensures('$result === CeEi::A')]
    public static function enumBackingIsRefused(): CeEi
    {
        return CeEi::A;
    }

    // PHP gives 'v1.0E+15', which depends on the precision setting.
    #[Pure]
    public static function floatToStringIsRefused(): string
    {
        return CeBig::S;
    }

    #[Ensures('$result === 5.0')]
    public static function widenedReadDirectly(): float
    {
        return CeW::F;
    }

    #[Ensures('$result === 1')]
    public static function typedSiblingFailsTheFile(): int
    {
        return CeLz::A;
    }

    #[Ensures('$result === 1')]
    public static function arrayKeyFailsTheFile(): int
    {
        return CeIk::A;
    }

    #[Ensures('$result === 1')]
    public static function bodyLiteralFailsTheFile(): int
    {
        return CeBody::A;
    }

    #[Ensures('$result === 1')]
    public static function globalConstantFailsTheFile(): int
    {
        return CeGlobal::A;
    }

    #[Ensures('$result === 1')]
    public static function topLevelCodeFailsTheFile(): int
    {
        return CeTopThrow::A;
    }

    #[Ensures('$result === 1')]
    public static function invalidEscapeFailsTheFile(): int
    {
        return CeEscape::A;
    }

    #[Ensures('$result === 1')]
    public static function forwardNeedFailsTheFile(): int
    {
        return CeForward::A;
    }

    #[Ensures('$result === 1')]
    public static function traitConflictFailsTheFile(): int
    {
        return CeTraitConflict::A;
    }

    #[Ensures('$result === 1')]
    public static function ambiguousConstantFailsTheFile(): int
    {
        return CeAmbiguous::A;
    }

    #[Ensures('$result === 1')]
    public static function traitCollisionFailsTheFile(): int
    {
        return CeCollision::A;
    }

    #[Ensures('$result === 1')]
    public static function traitDiamondIsAccepted(): int
    {
        return CeDiamond::A;
    }

    #[Ensures('$result === 1')]
    public static function inheritedMethodNextToAnInterfaceFailsTheFile(): int
    {
        return CeInheritedVsInterface::A;
    }

    // PHP answers true (the same array in memory); PHPStan folds false.
    #[Pure]
    public static function nanArrayIdentityIsRefused(): bool
    {
        return CeNan::B;
    }

    #[Ensures('$result === 3.38076510826901E+20')]
    public static function overflowingOctalIsReadAsPhpDoes(): float
    {
        return CeLiteral::O;
    }

    // php-parser's own value of the literal.
    #[Ensures('$result === 3.380765108269011E+20')]
    public static function overflowingOctalIsNotPhpParsersValue(): float
    {
        return CeLiteral::O;
    }

    #[Ensures('$result === 3.38076510826901E+20')]
    public static function overflowingOctalInABody(): float
    {
        return 0o44517010266202474120023;
    }

    #[Ensures('$result === 4611686018427387904')]
    public static function intPower(): int
    {
        return CeLiteral::BIG;
    }

    #[Pure]
    public static function floatPowerIsRefused(): float
    {
        return CeLiteral::RATE;
    }

    #[Ensures('$result === 2')]
    public static function traitConstantInAClassWhereItFits(): int
    {
        return CeScopedFits::C;
    }

    #[Pure]
    public static function traitConstantInAClassWhereItDoesNotFit(): int
    {
        return CeScopedBreaks::C;
    }

    #[Ensures('$result === 2')]
    public static function traitSelfIsTheFirstUsingClass(): int
    {
        return CeTwoUsersA::C;
    }

    #[Ensures('$result === 11')]
    public static function traitSelfIsTheSecondUsingClass(): int
    {
        return CeTwoUsersB::C;
    }

    #[Pure]
    public static function privateConstantOfAnotherClassIsRefused(): int
    {
        return CePr::R;
    }

    #[Pure]
    public static function unaryPlusOnNegativeZeroIsRefused(): float
    {
        return CeUPlus::P;
    }

    #[Ensures('$result === 1')]
    public static function staticCallLoadsTheParentFile(): int
    {
        return CeM::f();
    }

    #[Ensures('$result === 1')]
    public static function newEvaluatesEveryConstant(): int
    {
        $box = new CeD2(1);

        return $box->x;
    }

    #[Ensures('$result === CeLocal::A')]
    public static function enumOfTheVerifiedFile(): CeLocal
    {
        return CeLocal::from(1);
    }

    #[Ensures('$result === 2')]
    public static function automaticKeyAfterANegativeKey(): int
    {
        return count(CeTables::NEGATIVE);
    }

    #[Ensures('$result === "b"')]
    public static function keyAfterANegativeKey(): string
    {
        return CeTables::NEGATIVE[-4];
    }

    #[Ensures('$result === "a"')]
    public static function plusKeepsTheLeftKeysFirst(): string
    {
        return CeTables::PLUS[-5];
    }

    #[Ensures('$result === "x"')]
    public static function plusAddsTheMissingKeys(): string
    {
        return CeTables::PLUS[0];
    }

    #[Ensures('$result === 1.5')]
    public static function floatsOfATable(): float
    {
        return CeTables::MIXED[2];
    }

    #[Ensures('$result')]
    public static function nanOfATable(): bool
    {
        return is_nan(CeTables::MIXED[1]);
    }

    #[Pure]
    public static function keyOfAnIntUnderCoalesceIsRefused(): int
    {
        return CeTables::INT_KEY;
    }

    #[Pure]
    public static function constantOfABuiltInClassIsRefused(): string
    {
        return \DateTimeInterface::ATOM;
    }

    #[Ensures('$result === "\u{zz}"')]
    public static function invalidEscapeInAContractIsRejected(): string
    {
        return 'x';
    }

    #[Ensures('$result === 3.141592653589793')]
    public static function mathConstant(): float
    {
        return CeBuiltins::PI;
    }

    #[Ensures('$result === 8')]
    public static function intSize(): int
    {
        return CeBuiltins::SIZE;
    }

    #[Ensures('$result === 15')]
    public static function floatDigits(): int
    {
        return CeBuiltins::DIG;
    }

    #[Ensures('$result === 2.8284271247461903')]
    public static function mathConstantInArithmetic(): float
    {
        return CeBuiltins::ROOT;
    }

    #[Pure]
    public static function platformConstantIsRefused(): string
    {
        return CeBuiltins::EOL;
    }

    #[Ensures('$result !== null')]
    public static function tryFromOfAnEnumWithoutCases(int $x): ?CeNoCases
    {
        return CeNoCases::tryFrom($x);
    }

    #[Pure]
    public static function caseNamedLikeAnInterfaceConstant(): CeCaseNamed
    {
        return CeCaseNamed::A;
    }

    #[Ensures('$result === CeCaseNamedTwo::B')]
    public static function parameterOfAnEnumWithACaseNamedLikeAConstant(CeCaseNamedTwo $e): CeCaseNamedTwo
    {
        return $e;
    }

    #[Ensures('$result === CeCaseNamedTwo::A')]
    public static function tryFromOfACaseNamedLikeAConstant(): ?CeCaseNamedTwo
    {
        return CeCaseNamedTwo::tryFrom(1);
    }

    #[Ensures('$result === 2')]
    public static function valueOfACaseNamedLikeAConstant(): int
    {
        return CeCaseNamedTwo::B->value;
    }

    #[Ensures('$result === PHP_INT_MAX')]
    public static function fullyQualifiedNameEndingInABuiltIn(): int
    {
        return CeQualifiedUndefined::FULLY;
    }

    #[Ensures('$result !== $result')]
    public static function relativeNameEndingInABuiltIn(): float
    {
        return CeQualifiedUndefined::RELATIVE;
    }

    #[Ensures('$result > 3.1')]
    public static function qualifiedNameOfADeclaredConstant(): float
    {
        return CeQualifiedDeclared::QUALIFIED;
    }

    #[Ensures('$result === INF')]
    public static function importedConstantNamedLikeABuiltIn(): float
    {
        return CeImported::X;
    }

    #[Ensures('$result === PHP_INT_MAX')]
    public static function builtInImportedUnderAnotherName(): int
    {
        return CeImportedBuiltin::X;
    }

    #[Ensures('$result === CeQualifiedCase::A')]
    public static function caseOfAQualifiedNameEndingInABuiltIn(): ?CeQualifiedCase
    {
        return CeQualifiedCase::tryFrom(PHP_INT_MAX);
    }

    #[Ensures('$result === 1')]
    public static function globalConstantOfAQualifiedNameFailsTheFile(): int
    {
        return CeQualifiedGlobal::A;
    }

    #[Ensures('$result === PHP_INT_MAX')]
    public static function qualifiedNameEndingInABuiltInInABody(): int
    {
        return \Nope\PHP_INT_MAX;
    }

    #[Ensures('$result === 1')]
    public static function importOfADeclaredNameFailsTheFile(): int
    {
        return CeNameInUse::A;
    }

    #[Ensures('$result === 1')]
    public static function importUnderAReservedNameFailsTheFile(): int
    {
        return CeReservedImport::A;
    }

    #[Ensures('$result === 6')]
    public static function numericStringOperandIsRefused(): int
    {
        return CeOperand::PLUS;
    }

    #[Ensures('$result === "vArray"')]
    public static function arrayInAConcatenationIsRefused(): string
    {
        return CeConcatOperand::S;
    }

    // PHP names the constant whose initializer closes the cycle: CeCycleB::Y.
    #[Ensures('$result === 1')]
    public static function cycleThroughAnotherClassIsRefused(): int
    {
        return CeCycleA::X;
    }

    #[Ensures('$result === 1')]
    public static function cycleFromTheOtherEndIsRefused(): int
    {
        return CeCycleB::Y;
    }

    #[Ensures('$result === 1')]
    public static function constantThatReadsItselfIsRefused(): int
    {
        return CeCycleA::S;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

/**
 * Why {@see ConstantEvaluator} refuses a constant, an enum case, a property default or a file.
 *
 * {@see failure()} says what the refusal means for the check of a file, {@see phpFails()} whether PHP
 * itself fails where the rule refuses, which the differential test checks against the PHP binary.
 */
enum RefusalRule: string
{
    case OutsideGrammar = 'outside-grammar';
    case InvalidConstantExpression = 'invalid-constant-expression';
    case ConstantExpressionFrom85 = 'constant-expression-from-8-5';
    case FloatPower = 'float-power';
    case NanArrayIdentity = 'nan-array-identity';
    case InvalidEscape = 'invalid-escape';
    case NameInUse = 'name-in-use';
    case DeclaredName = 'declared-name';
    case TopLevelCode = 'top-level-code';
    case InternalClass = 'internal-class';
    case ClassName = 'class-name';
    case GlobalConstant = 'global-constant';
    case BuiltinConstant = 'builtin-constant';
    case ShadowedConstant = 'shadowed-constant';
    case OperandType = 'operand-type';
    case StringOffset = 'string-offset';
    case LooseCompare = 'loose-compare';
    case FloatToString = 'float-to-string';
    case FloatToInt = 'float-to-int';
    case NanToBool = 'nan-to-bool';
    case UnaryPlusNegativeZero = 'unary-plus-negative-zero';
    case OctalEscapeOverflow = 'octal-escape-overflow';
    case NullKey = 'null-key';
    case IllegalKeyArray = 'illegal-key-array';
    case IllegalKeyCase = 'illegal-key-case';
    case SpreadOperand = 'spread-operand';
    case MissingKey = 'missing-key';
    case NextElementOccupied = 'next-element-occupied';
    case DivisionByZero = 'division-by-zero';
    case NegativeShift = 'negative-shift';
    case ZeroNegativePower = 'zero-negative-power';
    case PureEnumValue = 'pure-enum-value';
    case Unresolved = 'unresolved';
    case DeclarationOrder = 'declaration-order';
    case TraitConflict = 'trait-conflict';
    case AmbiguousConstant = 'ambiguous-constant';
    case LinkError = 'link-error';
    case LinkUnmodelled = 'link-unmodelled';
    case TraitScope = 'trait-scope';
    case DeclarationNotFound = 'declaration-not-found';
    case NotAccessible = 'not-accessible';
    case Deprecated = 'deprecated';
    case Cycle = 'cycle';
    case DeclaredType = 'declared-type';
    case DeclaredTypeCase = 'declared-type-case';
    case DeclaredTypeUnresolved = 'declared-type-unresolved';
    case BackingType = 'backing-type';
    case DuplicateCase = 'duplicate-case';
    case CaseList = 'case-list';
    case Budget = 'budget';
    case HostUnexpected = 'host-unexpected';
    case FileUnreadable = 'file-unreadable';

    public function failure(): Failure
    {
        return match ($this) {
            self::InvalidConstantExpression, self::ConstantExpressionFrom85, self::InvalidEscape, self::NameInUse, self::DeclaredName, self::TopLevelCode,
            self::IllegalKeyArray, self::SpreadOperand, self::DeclarationOrder, self::TraitConflict, self::AmbiguousConstant,
            self::LinkError, self::LinkUnmodelled, self::DeclaredType, self::BackingType, self::DuplicateCase,
            self::FileUnreadable => Failure::CompileTime,
            self::IllegalKeyCase, self::MissingKey, self::NextElementOccupied, self::DivisionByZero, self::NegativeShift,
            self::PureEnumValue, self::TraitScope, self::Cycle, self::DeclaredTypeCase => Failure::RunTime,
            default => Failure::Conservative,
        };
    }

    /**
     * Whether PHP of that version fails (exception, fatal error or diagnostic) wherever this rule refuses.
     */
    public function phpFails(int $phpVersionId): bool
    {
        return match ($this) {
            self::InvalidConstantExpression, self::InvalidEscape, self::NameInUse, self::DeclaredName, self::IllegalKeyArray, self::IllegalKeyCase,
            self::SpreadOperand, self::MissingKey, self::NextElementOccupied, self::DivisionByZero, self::NegativeShift,
            self::PureEnumValue, self::Unresolved, self::AmbiguousConstant, self::LinkError, self::NotAccessible,
            self::Cycle, self::DeclaredType, self::DeclaredTypeCase, self::BackingType, self::DuplicateCase,
            self::OctalEscapeOverflow => true,
            self::ConstantExpressionFrom85 => $phpVersionId < 80500,
            self::NullKey, self::NanToBool => $phpVersionId >= 80500,
            self::ZeroNegativePower, self::Deprecated => $phpVersionId >= 80400,
            default => false,
        };
    }
}

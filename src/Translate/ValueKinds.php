<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * What the file check knows of an expression that the evaluator cannot evaluate: the kinds of value it
 * can have whatever its operands are ({@see of()}), and whether PHP's compile-time folder can ever reduce
 * it to a constant ({@see mayFold()}). Only a definite answer is relied on: ANY, and `true` for mayFold.
 */
final class ValueKinds
{
    public const INT = 1;
    public const FLOAT = 2;
    public const STRING = 4;
    public const BOOL = 8;
    public const NULL = 16;
    public const ARRAY = 32;
    public const OBJECT = 64;
    public const ANY = 128;

    /**
     * @param callable(Expr\ConstFetch): int $globalKinds the kinds of a global constant other than true, false and null
     * @param callable(Expr\ClassConstFetch): int $classConstantKinds the kinds of a constant of a class built into PHP or an extension, ANY otherwise
     */
    public static function of(Expr $expr, callable $globalKinds, callable $classConstantKinds): int
    {
        return match (true) {
            $expr instanceof Scalar\Int_ => self::INT,
            $expr instanceof Scalar\Float_ => self::FLOAT,
            $expr instanceof Scalar\String_, $expr instanceof Scalar\InterpolatedString => self::STRING,
            $expr instanceof Expr\ConstFetch => match ($expr->name->toLowerString()) {
                'true', 'false' => self::BOOL,
                'null' => self::NULL,
                default => $globalKinds($expr),
            },
            $expr instanceof Expr\Array_ => self::ARRAY,
            $expr instanceof Scalar\MagicConst\Line => self::INT,
            $expr instanceof Scalar\MagicConst => self::STRING,
            $expr instanceof Expr\ClassConstFetch => $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'class'
                ? self::STRING
                : $classConstantKinds($expr),
            $expr instanceof BinaryOp\Concat => self::STRING,
            $expr instanceof BinaryOp\Spaceship => self::INT,
            $expr instanceof BinaryOp\Coalesce => self::of($expr->right, $globalKinds, $classConstantKinds) | self::ANY,
            $expr instanceof BinaryOp\Equal, $expr instanceof BinaryOp\NotEqual, $expr instanceof BinaryOp\Identical,
            $expr instanceof BinaryOp\NotIdentical, $expr instanceof BinaryOp\Smaller, $expr instanceof BinaryOp\SmallerOrEqual,
            $expr instanceof BinaryOp\Greater, $expr instanceof BinaryOp\GreaterOrEqual, $expr instanceof BinaryOp\BooleanAnd,
            $expr instanceof BinaryOp\BooleanOr, $expr instanceof BinaryOp\LogicalAnd, $expr instanceof BinaryOp\LogicalOr,
            $expr instanceof BinaryOp\LogicalXor, $expr instanceof Expr\BooleanNot => self::BOOL,
            $expr instanceof BinaryOp\Plus => self::INT | self::FLOAT | self::ARRAY,
            $expr instanceof BinaryOp\Minus, $expr instanceof BinaryOp\Mul, $expr instanceof BinaryOp\Div, $expr instanceof BinaryOp\Pow,
            $expr instanceof Expr\UnaryMinus, $expr instanceof Expr\UnaryPlus => self::INT | self::FLOAT,
            $expr instanceof BinaryOp\Mod, $expr instanceof BinaryOp\ShiftLeft, $expr instanceof BinaryOp\ShiftRight => self::INT,
            $expr instanceof BinaryOp\BitwiseAnd, $expr instanceof BinaryOp\BitwiseOr, $expr instanceof BinaryOp\BitwiseXor,
            $expr instanceof Expr\BitwiseNot => self::INT | self::STRING,
            $expr instanceof Expr\Cast\Int_ => self::INT,
            $expr instanceof Expr\Cast\Double => self::FLOAT,
            $expr instanceof Expr\Cast\String_ => self::STRING,
            $expr instanceof Expr\Cast\Bool_ => self::BOOL,
            $expr instanceof Expr\Cast\Array_ => self::ARRAY,
            $expr instanceof Expr\Cast\Object_, $expr instanceof Expr\New_ => self::OBJECT,
            $expr instanceof Expr\Ternary => ($expr->if === null ? self::of($expr->cond, $globalKinds, $classConstantKinds) : self::of($expr->if, $globalKinds, $classConstantKinds))
                | self::of($expr->else, $globalKinds, $classConstantKinds),
            $expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'name' => self::STRING,
            default => self::ANY,
        };
    }

    /**
     * False only when PHP's compile-time folder (zend_eval_const_expr()) can never reduce the node to a
     * constant, whatever is loaded: then an array literal holding it is never folded.
     */
    public static function mayFold(Expr $expr): bool
    {
        if (
            $expr instanceof Expr\Variable || $expr instanceof Expr\FuncCall || $expr instanceof Expr\MethodCall
            || $expr instanceof Expr\StaticCall || $expr instanceof Expr\NullsafeMethodCall || $expr instanceof Expr\New_
            || $expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction || $expr instanceof Expr\Match_
            || $expr instanceof Expr\Isset_ || $expr instanceof Expr\Empty_ || $expr instanceof Expr\Assign
            || $expr instanceof Expr\AssignOp || $expr instanceof Expr\AssignRef || $expr instanceof Expr\PreInc
            || $expr instanceof Expr\PreDec || $expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec
            || $expr instanceof Expr\Include_ || $expr instanceof Expr\Yield_ || $expr instanceof Expr\YieldFrom
            || $expr instanceof Expr\Throw_ || $expr instanceof Expr\Print_ || $expr instanceof Expr\Exit_
            || $expr instanceof Expr\ShellExec || $expr instanceof Expr\Eval_ || $expr instanceof Expr\Clone_
            || $expr instanceof Expr\List_ || $expr instanceof Expr\StaticPropertyFetch
        ) {
            return false;
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Name && $expr->class->toLowerString() === 'static') {
            return false;
        }
        if (
            $expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalAnd
            || $expr instanceof BinaryOp\LogicalOr || $expr instanceof BinaryOp\Coalesce
        ) {
            // The side PHP takes decides: a left side that folds can make the right side disappear.
            return self::mayFold($expr->left);
        }
        if ($expr instanceof Expr\Ternary) {
            if (!self::mayFold($expr->cond)) {
                return false;
            }
            if ($expr->if === null) {
                return true;
            }

            return self::mayFold($expr->if) || self::mayFold($expr->else);
        }
        foreach ($expr->getSubNodeNames() as $name) {
            $child = $expr->$name;
            foreach (is_array($child) ? $child : [$child] as $node) {
                if ($node instanceof Node\ArrayItem) {
                    if (($node->key !== null && !self::mayFold($node->key)) || !self::mayFold($node->value)) {
                        return false;
                    }
                } elseif ($node instanceof Expr && !self::mayFold($node)) {
                    return false;
                }
            }
        }

        return true;
    }
}

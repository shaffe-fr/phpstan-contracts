<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use Closure;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;

/**
 * Whether a #[Requires] clause is a condition on the platform alone, and its truth on one platform. A
 * platform on which it is false is one where no call can satisfy the preconditions, so the method is not
 * proven there: every obligation would hold vacuously.
 *
 * A clause is a platform condition when it reads at least one modelled platform constant and is built only
 * from those constants, the keywords true and false, string literals, ===, !==, &&, ||, and, or, ! and
 * in_array(<constant>, [<string literals>], true). These are string identity and booleans, which PHP and
 * the contract language read alike, so the truth computed here is PHP's. Any other clause gives null and is
 * translated as usual.
 *
 * Names are read through the closures, which give the translator's own reading of a name in the namespace
 * of the method ({@see GlobalNames}), each `fn (Name): ?string`: the keyword PHP reads for the name, the
 * global constant PHP reads for it, and the lower-case global function PHP calls for it. So a name PHP
 * reads in a namespace (`\Nope\PHP_OS_FAMILY`, `namespace\in_array` in a namespace) is never part of a
 * platform condition.
 */
final class PlatformCondition
{
    /**
     * @param Closure(Name): ?string $keyword         'true', 'false' or 'null' when PHP reads the name as that keyword
     * @param Closure(Name): ?string $globalConstant  the global constant PHP reads for the name, null when it reads none
     * @param Closure(Name): ?string $globalFunction  the lower-case global function PHP calls for the name, null when it calls none
     */
    public static function truthOn(Expr $clause, Platform $platform, Closure $keyword, Closure $globalConstant, Closure $globalFunction): ?bool
    {
        $readsPlatform = false;
        $value = self::value($clause, $platform, $keyword, $globalConstant, $globalFunction, $readsPlatform);

        return $readsPlatform && is_bool($value) ? $value : null;
    }

    /**
     * The PHP value of a building block of a platform condition on the platform, or null when the
     * expression is not one.
     *
     * @param Closure(Name): ?string $keyword
     * @param Closure(Name): ?string $globalConstant
     * @param Closure(Name): ?string $globalFunction
     */
    private static function value(Expr $expr, Platform $platform, Closure $keyword, Closure $globalConstant, Closure $globalFunction, bool &$readsPlatform): string|bool|null
    {
        if ($expr instanceof ConstFetch) {
            $boolean = self::boolean($expr, $keyword);
            if ($boolean !== null) {
                return $boolean;
            }
            $constant = self::modelledConstant($expr, $keyword, $globalConstant);
            if ($constant === null) {
                return null;
            }
            $readsPlatform = true;

            return PlatformConstants::valueOn($constant, $platform);
        }
        if ($expr instanceof String_) {
            return self::literal($expr);
        }
        if ($expr instanceof BooleanNot) {
            $operand = self::value($expr->expr, $platform, $keyword, $globalConstant, $globalFunction, $readsPlatform);

            return is_bool($operand) ? !$operand : null;
        }
        if ($expr instanceof BooleanAnd || $expr instanceof LogicalAnd || $expr instanceof BooleanOr || $expr instanceof LogicalOr) {
            // Both sides are read whatever the left one gives: a clause is a platform condition by its form alone.
            $left = self::value($expr->left, $platform, $keyword, $globalConstant, $globalFunction, $readsPlatform);
            $right = self::value($expr->right, $platform, $keyword, $globalConstant, $globalFunction, $readsPlatform);
            if (!is_bool($left) || !is_bool($right)) {
                return null;
            }

            return $expr instanceof BooleanAnd || $expr instanceof LogicalAnd ? $left && $right : $left || $right;
        }
        if ($expr instanceof Identical || $expr instanceof NotIdentical) {
            $left = self::value($expr->left, $platform, $keyword, $globalConstant, $globalFunction, $readsPlatform);
            $right = self::value($expr->right, $platform, $keyword, $globalConstant, $globalFunction, $readsPlatform);
            // Two strings or two booleans: a comparison of a string with a boolean is left to the translator.
            if ($left === null || $right === null || gettype($left) !== gettype($right)) {
                return null;
            }

            return $expr instanceof Identical ? $left === $right : $left !== $right;
        }
        if ($expr instanceof FuncCall) {
            $found = self::inArray($expr, $platform, $keyword, $globalConstant, $globalFunction);
            if ($found !== null) {
                $readsPlatform = true;
            }

            return $found;
        }

        return null;
    }

    /**
     * `in_array(<modelled constant>, [<string literals>], true)`, with three positional arguments, called by
     * a name PHP reads as the global in_array().
     *
     * @param Closure(Name): ?string $keyword
     * @param Closure(Name): ?string $globalConstant
     * @param Closure(Name): ?string $globalFunction
     */
    private static function inArray(FuncCall $call, Platform $platform, Closure $keyword, Closure $globalConstant, Closure $globalFunction): ?bool
    {
        if (!$call->name instanceof Name || $globalFunction($call->name) !== 'in_array' || count($call->args) !== 3) {
            return null;
        }
        $values = [];
        foreach ($call->args as $argument) {
            if (!$argument instanceof Arg || $argument->name !== null || $argument->unpack || $argument->byRef) {
                return null;
            }
            $values[] = $argument->value;
        }
        [$needle, $haystack, $strict] = $values;
        if (!$needle instanceof ConstFetch || !$strict instanceof ConstFetch || self::boolean($strict, $keyword) !== true || !$haystack instanceof Array_) {
            return null;
        }
        $constant = self::modelledConstant($needle, $keyword, $globalConstant);
        if ($constant === null) {
            return null;
        }
        $strings = [];
        foreach ($haystack->items as $item) {
            if ($item->key !== null || $item->byRef || $item->unpack || !$item->value instanceof String_) {
                return null;
            }
            $string = self::literal($item->value);
            if ($string === null) {
                return null;
            }
            $strings[] = $string;
        }

        return in_array(PlatformConstants::valueOn($constant, $platform), $strings, true);
    }

    /**
     * The value of true or false, or null for any other name.
     *
     * @param Closure(Name): ?string $keyword
     */
    private static function boolean(ConstFetch $fetch, Closure $keyword): ?bool
    {
        return match ($keyword($fetch->name)) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }

    /**
     * The modelled constant PHP reads for the name, or null.
     *
     * @param Closure(Name): ?string $keyword
     * @param Closure(Name): ?string $globalConstant
     */
    private static function modelledConstant(ConstFetch $fetch, Closure $keyword, Closure $globalConstant): ?string
    {
        if ($keyword($fetch->name) !== null) {
            return null;
        }
        $constant = $globalConstant($fetch->name);

        return $constant !== null && PlatformConstants::isModelled($constant) ? $constant : null;
    }

    /**
     * A single- or double-quoted string, with the escapes the translator accepts.
     */
    private static function literal(String_ $string): ?string
    {
        $kind = $string->getAttribute('kind');
        if ($kind !== String_::KIND_SINGLE_QUOTED && $kind !== String_::KIND_DOUBLE_QUOTED) {
            return null;
        }
        $raw = $string->getAttribute('rawValue');
        if ($kind === String_::KIND_DOUBLE_QUOTED && is_string($raw) && PhpValues::invalidEscape($raw) !== null) {
            return null;
        }

        return $string->value;
    }
}

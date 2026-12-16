<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node\Stmt;

/**
 * The class scope PHP compiles a constant expression in, as far as it decides whether `self` and `parent`
 * are valid there (`zend_is_scope_known()` and `zend_ensure_valid_class_fetch_type()` in php-src).
 */
enum CompileScope
{
    /** A class that extends another: the members, methods and attributes of a class with `extends`. */
    case ClassWithParent;

    /** A class without `extends`, an interface or an enum: PHP rejects `parent::class` while it compiles. */
    case ClassWithoutParent;

    /** A function outside any class, also when it is declared inside a method: PHP rejects `self::class` and `parent::class`. */
    case NoClass;

    /** A trait, a closure, an arrow function or the top level of a file: PHP resolves `self` and `parent` only when it runs the code. */
    case Unknown;

    public static function of(Stmt\ClassLike $classLike): self
    {
        return match (true) {
            $classLike instanceof Stmt\Trait_ => self::Unknown,
            $classLike instanceof Stmt\Class_ && $classLike->extends !== null => self::ClassWithParent,
            default => self::ClassWithoutParent,
        };
    }
}

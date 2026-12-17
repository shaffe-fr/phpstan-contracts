<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node\Name;

/**
 * The one rule for what a written name reads, as PHP reads it in the namespace of the code: which global
 * constant or function a name may be, which names are the keywords true, false and null, and which class
 * a relative class name is. Every reader of the translation asks here instead of testing the form of a
 * name itself (NameRuleCensusTest keeps it so).
 *
 * The trees differ by reader. Initializers and method bodies are name-resolved: there a qualified,
 * relative or imported name is a Name\FullyQualified, and only an unqualified name stays a plain Name.
 * Contract strings are not resolved, so there a name arrives as written, a Name\Relative among them. A
 * contract string cannot see the file's imports, so a name in it is read as PHP reads it in a file
 * without any.
 */
final class GlobalNames
{
    private const KEYWORDS = ['true', 'false', 'null'];

    private const SPECIAL_CLASSES = ['self', 'static', 'parent'];

    /**
     * The global name PHP may read for the name: a fully qualified name of one segment, a relative name of
     * one segment in the global namespace, or an unqualified name, which the caller checks for shadowing.
     * Null for every other name, which PHP reads in a namespace only.
     */
    public static function globalName(Name $name, ?string $namespace): ?string
    {
        if (count($name->getParts()) !== 1) {
            return null;
        }
        if ($name instanceof Name\Relative && !self::isGlobalNamespace($namespace)) {
            return null;
        }

        return $name->getFirst();
    }

    /**
     * 'true', 'false' or 'null' when PHP reads the name as that keyword. No declaration can shadow a
     * keyword: PHP compiles an unqualified true to the value in every namespace.
     */
    public static function keyword(Name $name, ?string $namespace): ?string
    {
        $global = self::globalName($name, $namespace);
        if ($global === null) {
            return null;
        }
        $lower = strtolower($global);

        return in_array($lower, self::KEYWORDS, true) ? $lower : null;
    }

    /**
     * The namespaced name PHP tries first for an unqualified name in a namespace, the only name that can
     * shadow a global one; null for every other name.
     */
    public static function shadowCandidate(Name $name, ?string $namespace): ?string
    {
        if ($name instanceof Name\FullyQualified || $name instanceof Name\Relative || count($name->getParts()) !== 1 || self::isGlobalNamespace($namespace)) {
            return null;
        }

        return $namespace . '\\' . $name->getFirst();
    }

    /**
     * Whether PHP reads the global constant for the name: its global name, when no constant of the
     * namespace shadows it.
     */
    public static function isGlobalConstant(Lookups $lookups, ?string $namespace, Name $name): bool
    {
        if (self::globalName($name, $namespace) === null) {
            return false;
        }
        $candidate = self::shadowCandidate($name, $namespace);

        return $candidate === null || !$lookups->hasConstant(new Name\FullyQualified($candidate), null);
    }

    /**
     * Whether PHP calls the global function for the name: its global name, when no function of the
     * namespace shadows it.
     */
    public static function isGlobalFunction(Lookups $lookups, ?string $namespace, Name $name): bool
    {
        if (self::globalName($name, $namespace) === null) {
            return false;
        }
        $candidate = self::shadowCandidate($name, $namespace);

        return $candidate === null || !$lookups->hasFunction(new Name\FullyQualified($candidate), null);
    }

    /**
     * The lower-case name of the global function PHP calls for the name (function names are
     * case-insensitive), or null when it calls a function of a namespace.
     */
    public static function globalFunction(Lookups $lookups, ?string $namespace, Name $name): ?string
    {
        $global = self::globalName($name, $namespace);

        return $global !== null && self::isGlobalFunction($lookups, $namespace, $name) ? strtolower($global) : null;
    }

    /**
     * The name PHP reads, for messages: a relative or qualified name is read in the namespace, and an
     * unqualified name is given as written.
     */
    public static function resolvedName(Name $name, ?string $namespace): string
    {
        if ($name instanceof Name\FullyQualified) {
            return $name->toString();
        }
        if (($name instanceof Name\Relative || count($name->getParts()) > 1) && !self::isGlobalNamespace($namespace)) {
            return $namespace . '\\' . $name->toString();
        }

        return $name->toString();
    }

    /**
     * For a name PHP does not read as a global constant, its last segment when that is the name of a
     * built-in constant the extension knows (one it evaluates, one it models per platform, or one it
     * refuses by family), or a keyword (in lower case): such a name is a constant of a namespace that only
     * looks like the built-in one. Null otherwise.
     */
    public static function builtinLast(Name $name, ?string $namespace): ?string
    {
        if (self::globalName($name, $namespace) !== null) {
            return null;
        }
        $last = $name->getLast();
        if (in_array(strtolower($last), self::KEYWORDS, true)) {
            return strtolower($last);
        }
        $known = array_key_exists($last, InitializerInterpreter::BUILTIN_CONSTANTS)
            || array_key_exists($last, InitializerInterpreter::MATH_CONSTANTS)
            || PlatformConstants::isModelled($last)
            || PlatformConstants::family($last) !== null;

        return $known ? $last : null;
    }

    /**
     * The class name of a fully qualified name, unless it is \self, \static or \parent, which name no
     * class.
     */
    public static function fullyQualifiedClass(Name $name): ?string
    {
        if (!$name instanceof Name\FullyQualified || self::isSpecial($name)) {
            return null;
        }

        return $name->toString();
    }

    /**
     * The one class PHP reads for a relative class name: the rest of the name in the namespace of the
     * code. Null for any other name. Only a contract string holds a relative name.
     */
    public static function relativeClass(Name $name, ?string $namespace): ?string
    {
        if (!$name instanceof Name\Relative) {
            return null;
        }

        return self::isGlobalNamespace($namespace) ? $name->toString() : $namespace . '\\' . $name->toString();
    }

    /**
     * Whether the name is self, static or parent written fully qualified or relative (\self,
     * namespace\static), which PHP refuses to compile.
     */
    public static function misqualifiedSpecialClass(Name $name): bool
    {
        return ($name instanceof Name\FullyQualified || $name instanceof Name\Relative) && self::isSpecial($name);
    }

    private static function isSpecial(Name $name): bool
    {
        return count($name->getParts()) === 1 && in_array(strtolower($name->getFirst()), self::SPECIAL_CLASSES, true);
    }

    private static function isGlobalNamespace(?string $namespace): bool
    {
        return $namespace === null || $namespace === '';
    }
}

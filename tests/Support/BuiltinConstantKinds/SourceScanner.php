<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support\BuiltinConstantKinds;

use FilesystemIterator;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpstanContracts\Translate\ValueKinds;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Reads the kinds of the built-in constants that one php-src source tree declares, for the generated table
 * {@see \PhpstanContracts\Translate\BuiltinConstantKinds}. Two sources declare kinds:
 *
 * - the stubs (`*.stub.php`): global `const` statements, class constants and enum cases, whose kind comes from
 *   the declared type, the `@var` type or the literal value;
 * - the hand-written C registrations of the `.c` and `.h` files, except the generated `*_arginfo.h`:
 *   `REGISTER_{LONG,STRING,STRINGL,DOUBLE,BOOL}_CONSTANT` and their `MAIN_` and `NS_` forms, with a string
 *   literal as the name and `CONST_PERSISTENT` in the flags.
 *
 * A declaration inside a preprocessor block (`#if`, `#ifdef`, `#ifndef` up to its `#endif`, nested), or in a
 * file under a `win32` or `sapi` directory, exists only on some builds, systems or server APIs, so it gives no
 * kind. A name that a source declares with two kinds, or with a kind it cannot read, has no single kind.
 */
final class SourceScanner
{
    private const MACRO = '/\bREGISTER_(MAIN_|NS_)?(LONG|STRINGL|STRING|DOUBLE|BOOL)_CONSTANT\s*\(/';

    private const MACRO_KINDS = ['LONG' => ValueKinds::INT, 'STRING' => ValueKinds::STRING, 'STRINGL' => ValueKinds::STRING, 'DOUBLE' => ValueKinds::FLOAT, 'BOOL' => ValueKinds::BOOL];

    private const NAMED_KINDS = ['int' => ValueKinds::INT, 'float' => ValueKinds::FLOAT, 'string' => ValueKinds::STRING, 'bool' => ValueKinds::BOOL, 'true' => ValueKinds::BOOL, 'false' => ValueKinds::BOOL, 'null' => ValueKinds::NULL, 'array' => ValueKinds::ARRAY];

    /**
     * Whether a file of the tree, by its path relative to the root, is left out: it is built on one system
     * or for one server API only, or it is generated from a stub.
     */
    public static function excluded(string $relativePath): bool
    {
        $segments = explode('/', str_replace('\\', '/', $relativePath));
        $file = (string) array_pop($segments);

        return in_array('win32', $segments, true) || in_array('sapi', $segments, true) || str_ends_with($file, '_arginfo.h');
    }

    /**
     * The lines, numbered from 1, that are inside a preprocessor block.
     *
     * @return array<int, true>
     */
    public static function blockedLines(string $code): array
    {
        $blocked = [];
        $depth = 0;
        foreach (preg_split('/\r\n|\n|\r/', $code) ?: [] as $index => $line) {
            if (preg_match('/^\s*#\s*(ifdef|ifndef|if)\b/', $line) === 1) {
                $depth++;
            } elseif (preg_match('/^\s*#\s*endif\b/', $line) === 1) {
                $depth = max(0, $depth - 1);
            }
            if ($depth > 0) {
                $blocked[$index + 1] = true;
            }
        }

        return $blocked;
    }

    /**
     * The constants a stub declares outside every preprocessor block. A global constant is keyed by
     * {@see globalKey()}; a class-like by its lower-cased fully qualified name, with the lower-cased names of
     * the class-likes it extends or implements, and its own constants and enum cases (kind OBJECT).
     *
     * @return array{globals: list<array{string, ?int}>, classes: list<array{name: string, parents: list<string>, constants: list<array{string, ?int}>}>}
     */
    public static function stub(string $code): array
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        $traverser = new NodeTraverser(new NameResolver());
        $statements = $traverser->traverse($statements);
        $blocked = self::blockedLines($code);
        $globals = [];
        $classes = [];
        foreach (self::topLevel($statements) as $statement) {
            if (isset($blocked[$statement->getStartLine()])) {
                continue;
            }
            if ($statement instanceof Stmt\Const_) {
                foreach ($statement->consts as $const) {
                    if (!isset($blocked[$const->getStartLine()])) {
                        $globals[] = [self::globalKey(($const->namespacedName ?? $const->name)->toString()), self::kind(null, $statement->getDocComment(), $const->value)];
                    }
                }
            } elseif ($statement instanceof Stmt\ClassLike && $statement->namespacedName !== null) {
                $parents = match (true) {
                    $statement instanceof Stmt\Class_ => [...($statement->extends === null ? [] : [$statement->extends]), ...$statement->implements],
                    $statement instanceof Stmt\Interface_ => $statement->extends,
                    $statement instanceof Stmt\Enum_ => $statement->implements,
                    default => [],
                };
                $constants = [];
                foreach ($statement->stmts as $member) {
                    if (isset($blocked[$member->getStartLine()])) {
                        continue;
                    }
                    if ($member instanceof Stmt\ClassConst) {
                        foreach ($member->consts as $const) {
                            if (!isset($blocked[$const->getStartLine()])) {
                                $constants[] = [$const->name->toString(), self::kind($member->type, $member->getDocComment(), $const->value)];
                            }
                        }
                    } elseif ($member instanceof Stmt\EnumCase) {
                        $constants[] = [$member->name->toString(), ValueKinds::OBJECT];
                    }
                }
                $classes[] = [
                    'name' => $statement->namespacedName->toLowerString(),
                    'parents' => array_values(array_map(static fn (Node\Name $name): string => $name->toLowerString(), $parents)),
                    'constants' => $constants,
                ];
            }
        }

        return ['globals' => $globals, 'classes' => $classes];
    }

    /**
     * The persistent constants that hand-written C code registers with a literal name, outside every
     * preprocessor block.
     *
     * @return list<array{string, int, int}> key, kind, line
     */
    public static function registrations(string $code): array
    {
        $code = self::withoutComments($code);
        $blocked = self::blockedLines($code);
        preg_match_all(self::MACRO, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($matches as $match) {
            $offset = $match[0][1];
            $line = substr_count($code, "\n", 0, $offset) + 1;
            if (isset($blocked[$line])) {
                continue;
            }
            $arguments = self::arguments($code, $offset + strlen($match[0][0]));
            $namespaced = $match[1][0] === 'NS_';
            if ($arguments === null || count($arguments) < ($namespaced ? 4 : 3)) {
                continue;
            }
            $name = self::literalName($arguments[$namespaced ? 1 : 0]);
            $namespace = $namespaced ? self::literalName($arguments[0], true) : '';
            if ($name === null || $namespace === null || preg_match('/\bCONST_PERSISTENT\b/', $arguments[count($arguments) - 1]) !== 1) {
                continue;
            }
            $found[] = [self::globalKey($namespace === '' ? $name : $namespace . '\\' . $name), self::MACRO_KINDS[$match[2][0]], $line];
        }

        return $found;
    }

    /**
     * The key of a global constant: its exact name, with the namespace, which PHP compares without case,
     * in lower case.
     */
    public static function globalKey(string $name): string
    {
        $name = ltrim($name, '\\');
        $last = strrpos($name, '\\');

        return $last === false ? $name : strtolower(substr($name, 0, $last)) . substr($name, $last);
    }

    /**
     * Everything one source tree declares, by file.
     */
    public static function scan(string $root): Declarations
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $declarations = new Declarations(self::release($root));
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $paths[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            if (self::excluded($path)) {
                continue;
            }
            $isStub = str_ends_with($path, '.stub.php');
            if (!$isStub && !str_ends_with($path, '.c') && !str_ends_with($path, '.h')) {
                continue;
            }
            $code = file_get_contents($root . '/' . $path);
            if ($code === false) {
                throw new RuntimeException(sprintf('Cannot read %s/%s.', $root, $path));
            }
            if ($isStub) {
                $declarations->addStub($path, self::stub($code));
            } else {
                foreach (self::registrations($code) as [$key, $kind, $line]) {
                    $declarations->addRegistration($key, $kind, $path . ':' . $line);
                }
            }
        }

        return $declarations;
    }

    /**
     * The release tag of a source tree, from `main/php_version.h`.
     */
    public static function release(string $root): string
    {
        $header = @file_get_contents($root . '/main/php_version.h');
        if ($header === false || preg_match('/#define\s+PHP_VERSION\s+"([0-9]+\.[0-9]+\.[0-9]+)"/', $header, $match) !== 1) {
            throw new RuntimeException(sprintf('%s has no main/php_version.h with PHP_VERSION: give the root of a php-src release.', $root));
        }

        return 'php-' . $match[1];
    }

    /**
     * @param array<Node> $statements
     * @return list<Node\Stmt> the statements at the top level, inside namespace blocks too
     */
    private static function topLevel(array $statements): array
    {
        $found = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                array_push($found, ...self::topLevel($statement->stmts));
            } elseif ($statement instanceof Node\Stmt) {
                $found[] = $statement;
            }
        }

        return $found;
    }

    private static function kind(?Node $type, ?Doc $doc, Expr $value): ?int
    {
        if ($type !== null) {
            return $type instanceof Node\Identifier ? (self::NAMED_KINDS[$type->toLowerString()] ?? null) : null;
        }
        if ($doc !== null && preg_match('/@var\s+([^\s*]+)/', $doc->getText(), $match) === 1) {
            return self::NAMED_KINDS[strtolower($match[1])] ?? null;
        }
        if ($value instanceof Expr\UnaryMinus || $value instanceof Expr\UnaryPlus) {
            $value = $value->expr;
            if (!$value instanceof Scalar\Int_ && !$value instanceof Scalar\Float_) {
                return null;
            }
        }

        return match (true) {
            $value instanceof Scalar\Int_ => ValueKinds::INT,
            $value instanceof Scalar\Float_ => ValueKinds::FLOAT,
            $value instanceof Scalar\String_ => ValueKinds::STRING,
            $value instanceof Expr\Array_ => ValueKinds::ARRAY,
            $value instanceof Expr\ConstFetch && count($value->name->getParts()) === 1 => match ($value->name->toLowerString()) {
                'true', 'false' => ValueKinds::BOOL,
                'null' => ValueKinds::NULL,
                default => null,
            },
            default => null,
        };
    }

    /**
     * The C code with its comments blanked out, line breaks kept, so that line numbers do not move.
     */
    private static function withoutComments(string $code): string
    {
        $out = '';
        $length = strlen($code);
        $i = 0;
        while ($i < $length) {
            $char = $code[$i];
            $next = $code[$i + 1] ?? '';
            if ($char === '/' && $next === '*') {
                $end = strpos($code, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $out .= preg_replace('/[^\n]/', ' ', substr($code, $i, $end - $i));
                $i = $end;
            } elseif ($char === '/' && $next === '/') {
                $end = strpos($code, "\n", $i);
                $end = $end === false ? $length : $end;
                $out .= str_repeat(' ', $end - $i);
                $i = $end;
            } elseif ($char === '"' || $char === '\'') {
                $end = self::literalEnd($code, $i);
                $out .= substr($code, $i, $end - $i);
                $i = $end;
            } else {
                $out .= $char;
                $i++;
            }
        }

        return $out;
    }

    /**
     * The offset after the string or character literal that starts at $start.
     */
    private static function literalEnd(string $code, int $start): int
    {
        $quote = $code[$start];
        $length = strlen($code);
        for ($i = $start + 1; $i < $length; $i++) {
            if ($code[$i] === '\\') {
                $i++;
            } elseif ($code[$i] === $quote || $code[$i] === "\n") {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * The arguments of the call whose opening parenthesis ends just before $start, split at the commas of
     * the top level; null when the call is not closed.
     *
     * @return list<string>|null
     */
    private static function arguments(string $code, int $start): ?array
    {
        $arguments = [];
        $current = '';
        $depth = 1;
        $length = strlen($code);
        $i = $start;
        while ($i < $length) {
            $char = $code[$i];
            if ($char === '"' || $char === '\'') {
                $end = self::literalEnd($code, $i);
                $current .= substr($code, $i, $end - $i);
                $i = $end;
                continue;
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    $arguments[] = trim($current);

                    return $arguments;
                }
            } elseif ($char === ',' && $depth === 1) {
                $arguments[] = trim($current);
                $current = '';
                $i++;
                continue;
            }
            $current .= $char;
            $i++;
        }

        return null;
    }

    /**
     * The name a C string literal holds, or null when the argument is not one literal of a plain name.
     */
    private static function literalName(string $argument, bool $namespace = false): ?string
    {
        $pattern = $namespace ? '/^"([A-Za-z_][A-Za-z0-9_]*(?:\\\\\\\\[A-Za-z_][A-Za-z0-9_]*)*)"$/' : '/^"([A-Za-z_][A-Za-z0-9_]*)"$/';
        if (preg_match($pattern, $argument, $match) !== 1) {
            return null;
        }

        return str_replace('\\\\', '\\', $match[1]);
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * One file as PHP compiles it: its top-level statements in source order, the class-likes it declares
 * (at the top level or not), and the initializer of each of their constants, cases and property defaults.
 *
 * This is the only source of the initializer ASTs that {@see ConstantEvaluator} evaluates: they come
 * from the extension's own parse, which keeps the source text of every literal, never from
 * BetterReflection's cached expressions, which print a literal again from its value.
 */
final class CompiledFile
{
    /** @var list<array{Stmt, string|null}> top-level statements, with the namespace they are in */
    public readonly array $topLevel;

    /** @var list<array{Stmt\ClassLike, string|null, bool}> every class-like, with its namespace and whether it is a top-level statement */
    public readonly array $classLikes;

    /**
     * @param array<Node> $statements with every name resolved
     */
    public function __construct(
        public readonly string $path,
        public readonly array $statements,
        public readonly string $code,
    ) {
        $topLevel = [];
        $classLikes = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                $namespace = $statement->name?->toString();
                foreach ($statement->stmts as $inner) {
                    $topLevel[] = [$inner, $namespace];
                }
            } elseif ($statement instanceof Stmt) {
                $topLevel[] = [$statement, null];
            }
        }
        $top = [];
        foreach ($topLevel as [$statement]) {
            if ($statement instanceof Stmt\ClassLike) {
                $top[spl_object_id($statement)] = true;
            }
        }
        foreach ($topLevel as [$statement, $namespace]) {
            /** @var list<Stmt\ClassLike> $found */
            $found = (new NodeFinder())->findInstanceOf([$statement], Stmt\ClassLike::class);
            foreach ($found as $classLike) {
                $classLikes[] = [$classLike, $namespace, isset($top[spl_object_id($classLike)])];
            }
        }
        $this->topLevel = $topLevel;
        $this->classLikes = $classLikes;
    }

    /**
     * Every declaration of the class-like, wherever it is.
     *
     * @return list<array{Stmt\ClassLike, string|null, bool}>
     */
    public function declarations(string $class): array
    {
        return array_values(array_filter(
            $this->classLikes,
            static fn (array $entry): bool => $entry[0]->namespacedName !== null && strcasecmp($entry[0]->namespacedName->toString(), $class) === 0,
        ));
    }

    /**
     * The constant or case of that exact name declared by the class-like itself.
     *
     * @return array{Node\Expr, Stmt\ClassConst|Stmt\EnumCase}|null
     */
    public static function constant(Stmt\ClassLike $classLike, string $name): ?array
    {
        foreach ($classLike->stmts as $statement) {
            if ($statement instanceof Stmt\ClassConst) {
                foreach ($statement->consts as $const) {
                    if ($const->name->toString() === $name) {
                        return [$const->value, $statement];
                    }
                }
            }
            if ($statement instanceof Stmt\EnumCase && $statement->name->toString() === $name && $statement->expr !== null) {
                return [$statement->expr, $statement];
            }
        }

        return null;
    }

    /**
     * The names of the constants and cases the class-like declares itself.
     *
     * @return list<string>
     */
    public static function constantNames(Stmt\ClassLike $classLike): array
    {
        $names = [];
        foreach ($classLike->stmts as $statement) {
            if ($statement instanceof Stmt\ClassConst) {
                foreach ($statement->consts as $const) {
                    $names[] = $const->name->toString();
                }
            } elseif ($statement instanceof Stmt\EnumCase) {
                $names[] = $statement->name->toString();
            }
        }

        return $names;
    }

    /**
     * The properties the class-like declares itself, constructor promotion included.
     *
     * @return list<array{string, Node\Expr|null, Node|null, int, bool, Node}> name, default, type, flags, promoted, declaration
     */
    public static function properties(Stmt\ClassLike $classLike): array
    {
        $properties = [];
        foreach ($classLike->stmts as $statement) {
            if ($statement instanceof Stmt\Property) {
                foreach ($statement->props as $item) {
                    $properties[] = [$item->name->toString(), $item->default, $statement->type, $statement->flags, false, $statement];
                }
            }
            if ($statement instanceof Stmt\ClassMethod && $statement->name->toLowerString() === '__construct') {
                foreach ($statement->params as $param) {
                    if ($param->flags !== 0 && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                        $properties[] = [$param->var->name, null, $param->type, $param->flags, true, $param];
                    }
                }
            }
        }

        return $properties;
    }

    /**
     * @return list<string> lower-case names of the methods the class-like declares itself
     */
    public static function methodNames(Stmt\ClassLike $classLike): array
    {
        return array_map(static fn (Stmt\ClassMethod $method): string => $method->name->toLowerString(), $classLike->getMethods());
    }

    /**
     * The resolved names a class-like extends, implements (or extends, for an interface) and uses.
     *
     * @return array{string|null, list<string>, list<array{list<string>, bool}>} parent, interfaces as written (twice when written twice), trait uses with whether they have adaptations
     */
    public static function needs(Stmt\ClassLike $classLike): array
    {
        $parent = $classLike instanceof Stmt\Class_ ? $classLike->extends?->toString() : null;
        $interfaces = match (true) {
            $classLike instanceof Stmt\Class_, $classLike instanceof Stmt\Enum_ => array_values(array_map(static fn (Node\Name $name): string => $name->toString(), $classLike->implements)),
            $classLike instanceof Stmt\Interface_ => array_values(array_map(static fn (Node\Name $name): string => $name->toString(), $classLike->extends)),
            default => [],
        };
        $uses = [];
        foreach ($classLike->getTraitUses() as $use) {
            $uses[] = [array_values(array_map(static fn (Node\Name $name): string => $name->toString(), $use->traits)), $use->adaptations !== []];
        }

        return [$parent, $interfaces, $uses];
    }

    /**
     * @return list<string>
     */
    public static function attributeNames(Node $node): array
    {
        $names = [];
        if (property_exists($node, 'attrGroups')) {
            foreach ($node->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    $names[] = $attribute->name->toString();
                }
            }
        }

        return $names;
    }
}

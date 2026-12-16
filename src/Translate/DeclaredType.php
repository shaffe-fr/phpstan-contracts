<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;

/**
 * The native type of a constant, a property or a parameter, read from the parse, and PHP's coercion of a
 * value into it: an int is widened to a float when the type has `float` and no `int`, nothing else is
 * converted.
 *
 * A type is a disjunction of conjunctions of atoms (DNF). An atom is a lower-case built-in name
 * (`int`, `float`, ...) or a class name as written, with `self` and `parent` resolved.
 */
final class DeclaredType
{
    private const BUILTIN = ['int', 'float', 'string', 'bool', 'true', 'false', 'null', 'array', 'iterable', 'object', 'mixed', 'callable', 'void', 'never', 'static'];

    /**
     * @param list<list<string>> $disjuncts
     */
    private function __construct(
        public readonly array $disjuncts,
        public readonly string $written,
    ) {
    }

    /**
     * @param string|null $self the class `self` names, null where there is none
     * @param string|null $parent the class `parent` names
     */
    public static function fromNode(Node $type, ?string $self, ?string $parent): self
    {
        $atom = static function (Node $node) use ($self, $parent): string {
            if ($node instanceof Identifier) {
                return $node->toLowerString();
            }
            if ($node instanceof Name) {
                return match ($node->toLowerString()) {
                    'self' => $self ?? 'self',
                    'parent' => $parent ?? 'parent',
                    'static' => 'static',
                    default => $node->toString(),
                };
            }

            return '?';
        };
        $conjunction = static function (Node $node) use ($atom): array {
            if ($node instanceof IntersectionType) {
                return array_values(array_map($atom, $node->types));
            }

            return [$atom($node)];
        };

        if ($type instanceof NullableType) {
            $disjuncts = [$conjunction($type->type), ['null']];
            $written = '?' . self::print($type->type);
        } elseif ($type instanceof UnionType) {
            $disjuncts = array_map($conjunction, $type->types);
            $written = implode('|', array_map(static fn (Node $part): string => $part instanceof IntersectionType ? '(' . self::print($part) . ')' : self::print($part), $type->types));
        } else {
            $disjuncts = [$conjunction($type)];
            $written = self::print($type);
        }

        return new self(array_values($disjuncts), $written);
    }

    private static function print(Node $node): string
    {
        return match (true) {
            $node instanceof Identifier => $node->toString(),
            $node instanceof Name => $node->toString(),
            $node instanceof IntersectionType => implode('&', array_map(self::print(...), $node->types)),
            $node instanceof NullableType => '?' . self::print($node->type),
            $node instanceof UnionType => implode('|', array_map(self::print(...), $node->types)),
            default => '?',
        };
    }

    public function has(string $builtin): bool
    {
        foreach ($this->disjuncts as $conjunction) {
            if ($conjunction === [$builtin]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value PHP stores, or a refusal.
     *
     * @param callable(EnumCaseValue, string): ?bool $isA whether the case is an instance of the class, null when the class cannot be found
     * @param bool $literalNull the value is a parameter default written as the literal null, which makes the type nullable
     * @param string $what `Constant K::C`, `Property K::$p` or `Parameter $p of K::m()`
     * @param bool $parameter whether it is a parameter default, whose message differs
     */
    public function fit(mixed $value, callable $isA, bool $literalNull, string $what, bool $parameter = false): mixed
    {
        if ($this->has('mixed')) {
            return $value;
        }
        if ($value === null && $literalNull) {
            return null;
        }
        if ($value instanceof EnumCaseValue) {
            $unresolved = null;
            foreach ($this->disjuncts as $conjunction) {
                $fits = true;
                foreach ($conjunction as $atom) {
                    $answer = match (strtolower(ltrim($atom, '\\'))) {
                        'object', 'mixed', 'unitenum' => true,
                        'backedenum' => $isA($value, 'BackedEnum'),
                        default => in_array($atom, self::BUILTIN, true) || $atom === 'self' || $atom === 'parent' || $atom === '?' ? false : $isA($value, $atom),
                    };
                    if ($answer === null) {
                        $unresolved ??= $atom;
                        $fits = false;
                    } elseif (!$answer) {
                        $fits = false;
                    }
                }
                if ($fits) {
                    return $value;
                }
            }
            if ($unresolved !== null) {
                throw new ConstantRefusal(RefusalRule::DeclaredTypeUnresolved, sprintf(
                    '%s is declared %s, and the extension cannot find the class %s, so it cannot check that %s fits. Declare the enum, or an interface it implements that PHPStan can see.',
                    $what,
                    $this->written,
                    $unresolved,
                    $value->describe(),
                ));
            }
            throw new ConstantRefusal(RefusalRule::DeclaredTypeCase, sprintf(
                '%s is declared %s but its %s is %s, which is not a %s, so PHP throws a TypeError when it %s. Fix the declared type or the value.',
                $what,
                $this->written,
                str_starts_with($what, 'Constant') ? 'value' : 'default value',
                $value->describe(),
                $this->written,
                str_starts_with($what, 'Property') ? 'creates an object' : 'evaluates it',
            ));
        }

        $fits = match (true) {
            is_int($value) => $this->has('int') ? $value : ($this->has('float') ? (float) $value : self::class),
            is_float($value) => $this->has('float') ? $value : self::class,
            is_string($value) => $this->has('string') ? $value : self::class,
            is_bool($value) => $this->has('bool') || $this->has($value ? 'true' : 'false') ? $value : self::class,
            $value === null => $this->has('null') ? null : self::class,
            is_array($value) => $this->has('array') || $this->has('iterable') ? $value : self::class,
            default => self::class,
        };
        if ($fits !== self::class) {
            return $fits;
        }

        throw new ConstantRefusal(RefusalRule::DeclaredType, sprintf(
            $parameter
                ? '%s is declared %s but its default value is %s: PHP stops the whole file with a fatal error when it computes the value while compiling, and throws a TypeError when the default is used. Fix the declared type or the value.'
                : '%s is declared %s but its %s is %s: PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling. Fix the declared type or the value.',
            ...($parameter ? [$what, $this->written, PhpValues::describe($value)] : [$what, $this->written, str_starts_with($what, 'Constant') ? 'value' : 'default value', PhpValues::describe($value)]),
        ));
    }

    /**
     * Whether every value of the kinds fits the type ({@see ValueKinds}), an int fitting a type with a float.
     */
    public function fitsKinds(int $kinds): bool
    {
        if ($this->has('mixed')) {
            return true;
        }
        if (($kinds & ValueKinds::ANY) !== 0) {
            return false;
        }
        $checks = [
            ValueKinds::INT => $this->has('int') || $this->has('float'),
            ValueKinds::FLOAT => $this->has('float'),
            ValueKinds::STRING => $this->has('string'),
            ValueKinds::BOOL => $this->has('bool'),
            ValueKinds::NULL => $this->has('null'),
            ValueKinds::ARRAY => $this->has('array') || $this->has('iterable'),
            ValueKinds::OBJECT => false,
        ];
        foreach ($checks as $kind => $fits) {
            if (($kinds & $kind) !== 0 && !$fits) {
                return false;
            }
        }

        return true;
    }
}

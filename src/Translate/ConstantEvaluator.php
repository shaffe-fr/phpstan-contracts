<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PHPStan\BetterReflection\Reflection\ReflectionClass as BetterClass;
use PHPStan\BetterReflection\Reflection\ReflectionEnum as BetterEnum;
use PhpstanContracts\Exception\InvariantViolation;
use PHPStan\Reflection\ClassReflection;
use Throwable;

/**
 * The only source of the values of class constants, enum cases and property defaults that the
 * translation uses. A value is used only when this evaluator computes it exactly as PHP does, from the
 * initializer's own parse ({@see CompiledFile}) and over the grammar of {@see InitializerInterpreter};
 * anything else is refused with a {@see ConstantRefusal} that says what to write instead. PHPStan's folded
 * value of an initializer is never read here.
 *
 * Each access also makes PHP evaluate other members (a whole backed enum, every member of a class at
 * `new`) and compile and include files: the access is accepted only when all of that succeeds too
 * ({@see FileCheck}).
 *
 * Every result kept across requests carries what computing it read, so that PHPStan's result cache
 * re-analyses a proof when one of those files changes ({@see Lookups::capture()}).
 */
final class ConstantEvaluator implements MemberSource
{
    public const MAX_HEIGHT = 256;

    /** The parsed files kept, least recently used first: a parse takes about 70 times the size of the file. */
    private const FILE_CAPACITY = 128;

    /** @var array<string, array{bool, mixed, array<string, string>, int, Dependencies}> memo key => [accepted, value or refusal, touched classes, height, what it read] */
    private array $members = [];

    /** @var array<string, array{string, string}> the members being evaluated, outermost first: key => [scope class, name] */
    private array $stack = [];

    /** @var array<int, array<string, string>> the classes touched by each evaluation in progress, innermost last */
    private array $touched = [];

    /** @var array<int, int> the largest height of the members fetched by each evaluation in progress */
    private array $heights = [];

    /** @var array<string, array{bool, mixed, array<string, string>, Dependencies}> lower-case enum => [accepted, case values or refusal, touched classes, what it read] */
    private array $loads = [];

    /** @var array<string, array{string|null, CompiledFile|string}> path key => [contents key, the file or why it cannot be had] */
    private array $files = [];

    /** @var array<string, array{?ConstantRefusal, Dependencies}> */
    private array $overlaps = [];

    private readonly InitializerInterpreter $interpreter;

    private ?FileCheck $fileCheck = null;

    /**
     * Whether the values asked for decide a PHPDoc type: PHP never evaluates them there, so reading a
     * `#[\Deprecated]` member runs no error handler. They are memoized apart.
     */
    private bool $phpDoc = false;

    /** @var array<string, int> rule or check => times reached, for the coverage of the differential test */
    public static array $coverage = [];

    public function __construct(
        private readonly Lookups $lookups,
        private readonly SourceFiles $sources,
    ) {
        $this->interpreter = new InitializerInterpreter($this);
    }

    public function lookups(): Lookups
    {
        return $this->lookups;
    }

    public function interpreter(): InitializerInterpreter
    {
        return new InitializerInterpreter($this);
    }

    // ----- Public API -----

    /**
     * A read of `K::C` in a method body or a contract: the translator has resolved `K`, checked late
     * static binding and checked visibility from the method.
     *
     * @throws ConstantRefusal
     */
    public function classConstant(string $class, string $name, LoadedFiles $loaded): mixed
    {
        return $this->guarded(function () use ($class, $name, $loaded): mixed {
            $reflection = $this->requireClass($class, sprintf('Constant %s::%s', $class, $name));
            if ($reflection->isBuiltin()) {
                throw new ConstantRefusal(RefusalRule::InternalClass, sprintf(
                    'Constant %s::%s belongs to a class built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.',
                    $reflection->getDisplayName(),
                    $name,
                ));
            }
            if ($this->isCase($reflection, $name)) {
                return $this->enumCase($class, $name, $loaded);
            }
            $this->checkDeprecated($reflection, $name);
            [$value, $touched] = $this->collect(fn (): mixed => $this->constantValue($reflection, $name));
            $touched[strtolower($reflection->getName())] = $reflection->getName();
            if ($reflection->isBackedEnum()) {
                // PHP 8.5 does not always evaluate the cases when a constant of the enum is read: conservative.
                $touched += $this->loadTouching($reflection, true);
            }
            $this->checkClosure($touched, $loaded, $reflection->getName());

            return $value;
        });
    }

    /**
     * A read of a case in a method body or a contract.
     *
     * @throws ConstantRefusal
     */
    public function enumCase(string $enum, string $case, LoadedFiles $loaded): EnumCaseValue
    {
        return $this->guarded(function () use ($enum, $case, $loaded): EnumCaseValue {
            $reflection = $this->requireClass($enum, sprintf('Enum case %s::%s', $enum, $case));
            if ($reflection->isBuiltin()) {
                throw new ConstantRefusal(RefusalRule::InternalClass, sprintf(
                    'Enum case %s::%s belongs to an enum built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.',
                    $reflection->getDisplayName(),
                    $case,
                ));
            }
            $this->checkDeprecated($reflection, $case);
            $touched = [strtolower($reflection->getName()) => $reflection->getName()];
            if ($reflection->isBackedEnum()) {
                $touched += $this->loadTouching($reflection, false);
            }
            $this->checkClosure($touched, $loaded, $reflection->getName());

            return new EnumCaseValue($reflection->getName(), $case);
        });
    }

    /**
     * The cases of an enum with their backing value (null for a pure enum). For a backed enum this is the
     * whole load PHP performs on its first use, and no file check, so the result does not depend on the
     * verified method.
     *
     * @return array<string, int|string|null>
     * @throws ConstantRefusal
     */
    public function enum(string $enum): array
    {
        return $this->guarded(function () use ($enum): array {
            $reflection = $this->requireClass($enum, 'Enum ' . $enum);
            if ($reflection->isBuiltin()) {
                throw new ConstantRefusal(RefusalRule::InternalClass, sprintf('Enum %s is built into PHP or an extension, whose values the extension does not take from its stubs. Declare an enum of your own and use it instead.', $reflection->getDisplayName()));
            }
            $names = $this->caseNames($reflection);
            if (!$reflection->isBackedEnum()) {
                return array_fill_keys($names, null);
            }

            return $this->load($reflection, false)[0];
        });
    }

    /**
     * The cases of an enum as its declaration lists them. The translation builds the enum's type from
     * them, and PHPStan's own types of the enum from its reflection: when the two lists differ, the enum
     * is refused, so that no proof mixes them.
     *
     * @return list<string>
     * @throws ConstantRefusal
     */
    public function caseNames(ClassReflection $enum): array
    {
        return $this->guarded(function () use ($enum): array {
            [$classLike] = $this->declaration($enum->getName(), $enum->getFileName(), null);
            $declared = [];
            foreach ($classLike->stmts as $statement) {
                if ($statement instanceof Stmt\EnumCase) {
                    $declared[] = $statement->name->toString();
                }
            }
            $reported = array_map(strval(...), array_keys($enum->getEnumCases()));
            if ($declared === $reported) {
                return $declared;
            }
            $missing = array_values(array_diff($declared, $reported));
            if ($missing !== []) {
                $case = $missing[0];
                $source = null;
                foreach ($enum->getInterfaces() as $interface) {
                    if (!$interface->isBuiltin() && $this->betterClass($interface)->hasConstant(self::named($case))) {
                        $source = $interface->getDisplayName();
                        break;
                    }
                }

                throw new ConstantRefusal(RefusalRule::CaseList, sprintf(
                    'Enum %s declares the case %s, which PHPStan does not report as a case%s, so the types PHPStan gives the enum are not the ones PHP gives. Rename the case %s%s.',
                    $enum->getDisplayName(),
                    $case,
                    $source === null ? '' : sprintf(' because the enum also gets a constant %s from the interface %s', $case, $source),
                    $case,
                    $source === null ? '' : sprintf(', or the constant %s of %s', $case, $source),
                ));
            }

            throw new ConstantRefusal(RefusalRule::CaseList, sprintf(
                'PHPStan reports the cases %s for enum %s, whose declaration lists %s, so the types PHPStan gives the enum are not the ones PHP gives. Let PHPStan read the declaration of the enum, not a stub that redeclares it.',
                implode(', ', $reported),
                $enum->getDisplayName(),
                $declared === [] ? 'none' : implode(', ', $declared),
            ));
        });
    }

    /**
     * `from()`, `tryFrom()` and `->value` in the verified code: the files that the load of the enum
     * makes PHP compile and include.
     *
     * @throws ConstantRefusal
     */
    public function enumUse(string $enum, LoadedFiles $loaded): void
    {
        $this->guarded(function () use ($enum, $loaded): null {
            $reflection = $this->requireClass($enum, 'Enum ' . $enum);
            $touched = [strtolower($reflection->getName()) => $reflection->getName()];
            if ($reflection->isBackedEnum()) {
                $touched += $this->loadTouching($reflection, false);
            }
            $this->checkClosure($touched, $loaded, $reflection->getName());

            return null;
        });
    }

    /**
     * `new C(...)`: PHP evaluates every constant of the class, its parents, interfaces and traits, and
     * every property default, instance and static.
     *
     * @throws ConstantRefusal
     */
    public function instantiation(string $class, LoadedFiles $loaded): void
    {
        $this->guarded(function () use ($class, $loaded): null {
            $reflection = $this->requireClass($class, 'Class ' . $class);
            [, $touched] = $this->collect(function () use ($reflection): null {
                $this->evaluateEveryMember($reflection);

                return null;
            });
            $touched[strtolower($reflection->getName())] = $reflection->getName();
            $this->checkClosure($touched, $loaded, $reflection->getName());

            return null;
        });
    }

    /**
     * An inlined static call: PHP loads the class, its ancestors, interfaces and traits.
     *
     * @throws ConstantRefusal
     */
    public function classLoad(string $class, LoadedFiles $loaded): void
    {
        $this->guarded(function () use ($class, $loaded): null {
            $reflection = $this->requireClass($class, 'Class ' . $class);
            $this->checkClosure([strtolower($reflection->getName()) => $reflection->getName()], $loaded, $reflection->getName());

            return null;
        });
    }

    /**
     * The value of a constant or case that a PHPDoc type reads, or a refusal. PHP never evaluates it
     * there; the value only decides the type, so no load and no file check are required.
     *
     * @throws ConstantRefusal
     */
    public function phpDocValue(ClassReflection $class, string $name): mixed
    {
        return $this->guarded(function () use ($class, $name): mixed {
            if ($class->isBuiltin()) {
                throw new ConstantRefusal(RefusalRule::InternalClass, sprintf('Constant %s::%s belongs to a class built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.', $class->getDisplayName(), $name));
            }
            $outer = $this->phpDoc;
            $this->phpDoc = true;
            try {
                if ($this->isCase($class, $name)) {
                    return $class->isBackedEnum() ? $this->caseMember($class, $name) : new EnumCaseValue($class->getName(), $name);
                }

                return $this->constantValue($class, $name);
            } finally {
                $this->phpDoc = $outer;
            }
        });
    }

    // ----- MemberSource -----

    public function fetch(EvaluationScope $scope, ClassConstFetch $fetch, string $subject): mixed
    {
        assert($fetch->class instanceof Name && $fetch->name instanceof Node\Identifier);
        $name = $fetch->name->toString();
        $written = $fetch->class->toString();
        $className = match ($fetch->class->toLowerString()) {
            'self' => $scope->class ?? throw new ConstantRefusal(RefusalRule::Unresolved, sprintf('%s reads self::%s outside a class, which cannot be resolved, so PHP throws an Error. Fix the name, or let PHPStan see the file that declares it.', $subject, $name)),
            'parent' => $scope->parent ?? throw new ConstantRefusal(RefusalRule::Unresolved, sprintf('%s reads parent::%s, but there is no parent class, so PHP throws an Error. Fix the name, or let PHPStan see the file that declares it.', $subject, $name)),
            default => $written,
        };
        if (!$this->lookups->hasClass($className)) {
            throw self::unresolved($subject, $className, $name);
        }
        $class = $this->lookups->getClass($className);
        if ($class->isBuiltin()) {
            throw new ConstantRefusal(RefusalRule::InternalClass, sprintf(
                '%s reads %s::%s, a constant of a class built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.',
                $subject,
                $class->getDisplayName(),
                $name,
            ));
        }
        if ($class->isTrait()) {
            throw new ConstantRefusal(RefusalRule::Unresolved, sprintf('%s reads %s::%s directly from a trait, so PHP throws an Error. Read it through a class that uses the trait.', $subject, $class->getDisplayName(), $name));
        }
        $this->touch($class);
        if ($this->isCase($class, $name)) {
            $this->checkDeprecated($class, $name);

            return new EnumCaseValue($class->getName(), $name);
        }
        $constant = $this->betterClass($class)->getConstant(self::named($name));
        if ($constant === null) {
            throw self::unresolved($subject, $class->getDisplayName(), $name);
        }
        $owner = $constant->getDeclaringClass()->isTrait() ? $constant->getImplementingClass() : $constant->getDeclaringClass();
        if (!$constant->isPublic() && !$this->visible($scope, $owner->getName(), $constant->isPrivate())) {
            throw new ConstantRefusal(RefusalRule::NotAccessible, sprintf(
                '%s reads the %s constant %s::%s, which %s cannot access, so PHP throws an Error. Make the constant public, or read it from a class that can access it.',
                $subject,
                $constant->isPrivate() ? 'private' : 'protected',
                $class->getDisplayName(),
                $name,
                $scope->class ?? 'code outside a class',
            ));
        }
        $this->checkDeprecated($class, $name);

        return $this->constantValue($class, $name);
    }

    public function caseValue(EnumCaseValue $case, string $subject): int|string
    {
        $enum = $this->lookups->getClass($case->enum);
        if (!$enum->isBackedEnum()) {
            throw new ConstantRefusal(RefusalRule::PureEnumValue, sprintf(
                '%s reads ->value of %s, but %s is not a backed enum: PHP raises a warning and uses null. Read ->name, or back the enum with int or string.',
                $subject,
                $case->describe(),
                $enum->getDisplayName(),
            ));
        }
        $value = $this->caseMember($enum, $case->case);
        if (!is_int($value) && !is_string($value)) {
            // Read inside an initializer, PHP returns that value unchecked; it throws when it loads the enum.
            throw new ConstantRefusal(RefusalRule::BackingType, sprintf(
                '%s reads ->value of %s, whose value is %s, but the enum is backed by %s, so PHP throws a TypeError when it evaluates the enum. Fix the value or the backing type.',
                $subject,
                $case->describe(),
                PhpValues::describe($value),
                $this->backingType($enum),
            ), overApproximated: true);
        }

        return $value;
    }

    public function hasNamespacedConstant(string $name): bool
    {
        return $this->lookups->hasConstant(new Name\FullyQualified($name), null);
    }

    public function hasUserConstant(string $name, ?string $namespace): bool
    {
        $fq = new Name\FullyQualified($name);
        if (!$this->lookups->hasConstant($fq, null)) {
            return false;
        }

        return !$this->lookups->getConstant($fq, null)->isBuiltin()->yes();
    }

    public function platformConstant(string $name): string
    {
        return $this->lookups->platformConstant($name);
    }

    // ----- Members -----

    /**
     * The stored value of a constant of a class, as PHP evaluates it in its scope, with its declared type
     * applied. The class is the one it is read from: its composition decides whether the value can be
     * known on every supported version.
     */
    public function constantValue(ClassReflection $class, string $name): mixed
    {
        $overlap = $this->overlap($class, 'constant', $name);
        if ($overlap !== null) {
            throw $overlap;
        }
        $better = $this->betterClass($class);
        $constant = $better->getConstant(self::named($name)) ?? throw self::unresolved('The read', $class->getDisplayName(), $name);
        $declaring = $constant->getDeclaringClass();
        $scope = $declaring->isTrait() ? $constant->getImplementingClass() : $declaring;
        $scopeClass = $this->lookups->getClass($scope->getName());

        return $this->member($scopeClass->getName(), 'const', $name, function () use ($declaring, $scopeClass, $name): mixed {
            [$classLike, $namespace] = $this->declaration($declaring->getName(), $declaring->getFileName(), $name);
            $found = CompiledFile::constant($classLike, $name);
            if ($found === null || !$found[1] instanceof Stmt\ClassConst) {
                throw $this->notFound($scopeClass->getDisplayName(), $name, (string) $declaring->getFileName(), 'the parse of that file has no such member');
            }
            [$initializer, $statement] = $found;
            $subject = sprintf('The initializer of %s::%s', $scopeClass->getDisplayName(), $name);
            $value = $this->interpreter->evaluate($initializer, $this->scopeOf($scopeClass, $namespace), $subject);
            if ($statement->type !== null) {
                $value = DeclaredType::fromNode($statement->type, $scopeClass->getName(), $scopeClass->getParentClass()?->getName())
                    ->fit($value, $this->isA(...), false, sprintf('Constant %s::%s', $scopeClass->getDisplayName(), $name));
            }

            return $value;
        });
    }

    /**
     * The value written for a case of a backed enum, before the load checks it against the backing type.
     */
    public function caseMember(ClassReflection $enum, string $case): mixed
    {
        return $this->member($enum->getName(), 'const', $case, function () use ($enum, $case): mixed {
            [$classLike, $namespace] = $this->declaration($enum->getName(), $enum->getFileName(), $case);
            $found = CompiledFile::constant($classLike, $case);
            if ($found === null || !$found[1] instanceof Stmt\EnumCase) {
                throw $this->notFound($enum->getDisplayName(), $case, (string) $enum->getFileName(), 'the parse of that file has no such member');
            }

            return $this->interpreter->evaluate($found[0], $this->scopeOf($enum, $namespace), sprintf('The value of case %s::%s', $enum->getDisplayName(), $case));
        });
    }

    /**
     * The default of a property declared in a class-like (or in a trait, evaluated in the class using it).
     */
    public function propertyDefault(ClassReflection $scopeClass, Stmt\ClassLike $declaring, ?string $namespace, string $property, bool $static): mixed
    {
        return $this->member($scopeClass->getName(), $static ? 'static' : 'prop', $property, function () use ($scopeClass, $declaring, $namespace, $property): mixed {
            foreach (CompiledFile::properties($declaring) as [$name, $default, $type, , $promoted]) {
                if ($name !== $property || $promoted) {
                    continue;
                }
                $value = $default === null ? null : $this->interpreter->evaluate($default, $this->scopeOf($scopeClass, $namespace), sprintf('The default value of %s::$%s', $scopeClass->getDisplayName(), $name));
                if ($default !== null && $type !== null) {
                    $value = DeclaredType::fromNode($type, $scopeClass->getName(), $scopeClass->getParentClass()?->getName())
                        ->fit($value, $this->isA(...), false, sprintf('Property %s::$%s', $scopeClass->getDisplayName(), $name));
                }

                return $value;
            }

            return null;
        });
    }

    /**
     * Evaluates a member once, memoized under (scope class, kind, name) with the classes it touched and
     * what it read.
     *
     * @param callable(): mixed $compute
     */
    public function member(string $scopeClass, string $kind, string $name, callable $compute): mixed
    {
        $key = strtolower($scopeClass) . "\0" . $kind . "\0" . $name . ($this->phpDoc ? "\0phpdoc" : '');
        if (isset($this->members[$key])) {
            [$accepted, $result, $touched, $height, $dependencies] = $this->members[$key];
            $this->lookups->replay($dependencies);
            $this->merge($touched, $height);
            if (!$accepted) {
                throw $result;
            }

            return $result;
        }
        if (isset($this->stack[$key])) {
            // The member evaluated last is the one whose initializer reads $key again: PHP names it.
            [$closingClass, $closingName] = end($this->stack);
            throw new ConstantRefusal(RefusalRule::Cycle, array_key_last($this->stack) === $key
                ? sprintf('The initializer of %s::%s reads itself, so PHP throws an Error. Break the cycle.', $scopeClass, $name)
                : sprintf('The initializer of %s::%s refers to itself through %s::%s, so PHP throws an Error. Break the cycle.', $scopeClass, $name, $closingClass, $closingName),
                // Not kept for the other members of the cycle, so that a read of each names the cycle from its own end.
                memoizable: false);
        }
        if (count($this->stack) >= self::MAX_HEIGHT) {
            throw new ConstantRefusal(RefusalRule::Budget, sprintf('The initializer of %s::%s builds a value larger than the extension evaluates (a chain of constants over %d). Split the table.', $scopeClass, $name, self::MAX_HEIGHT), memoizable: false);
        }

        $this->stack[$key] = [$scopeClass, $name];
        $this->touched[] = [];
        $this->heights[] = 0;
        try {
            [$outcome, $dependencies] = $this->lookups->capture(static function () use ($compute): array {
                try {
                    return [true, $compute()];
                } catch (ConstantRefusal $refusal) {
                    return [false, $refusal];
                }
            });
        } finally {
            unset($this->stack[$key]);
            $touched = array_pop($this->touched);
            $height = array_pop($this->heights) + 1;
        }
        [$accepted, $result] = $outcome;
        if ($accepted && $height > self::MAX_HEIGHT) {
            [$accepted, $result] = [false, new ConstantRefusal(RefusalRule::Budget, sprintf('The initializer of %s::%s builds a value larger than the extension evaluates (a chain of constants over %d). Split the table.', $scopeClass, $name, self::MAX_HEIGHT))];
        }
        if ($accepted || $result->memoizable) {
            $this->members[$key] = [$accepted, $result, $touched, $height, $dependencies];
        }
        $this->merge($touched, $height);
        if (!$accepted) {
            throw $result;
        }

        return $result;
    }

    /**
     * The test-only view of a memoized member, for the differential test.
     */
    public function memoized(string $scopeClass, string $kind, string $name): mixed
    {
        $entry = $this->members[strtolower($scopeClass) . "\0" . $kind . "\0" . $name] ?? null;

        return $entry !== null && $entry[0] ? $entry[1] : null;
    }

    /**
     * @param array<string, string> $touched
     */
    private function merge(array $touched, int $height): void
    {
        $top = array_key_last($this->touched);
        if ($top !== null) {
            $this->touched[$top] += $touched;
            $this->heights[$top] = max($this->heights[$top], $height);
        }
    }

    private function touch(ClassReflection $class): void
    {
        $top = array_key_last($this->touched);
        if ($top !== null) {
            $this->touched[$top][strtolower($class->getName())] = $class->getName();
        }
    }

    /**
     * Runs an evaluation and returns its result with the classes it touched.
     *
     * @template T
     * @param callable(): T $compute
     * @return array{T, array<string, string>}
     */
    public function collect(callable $compute): array
    {
        $this->touched[] = [];
        $this->heights[] = 0;
        try {
            $result = $compute();
        } finally {
            $touched = array_pop($this->touched);
            array_pop($this->heights);
            $this->merge($touched, 0);
        }

        return [$result, $touched];
    }

    /**
     * Every constant and property default that PHP evaluates at `new`.
     */
    private function evaluateEveryMember(ClassReflection $class): void
    {
        $chain = [$class];
        for ($parent = $class->getParentClass(); $parent !== null; $parent = $parent->getParentClass()) {
            $chain[] = $parent;
        }
        foreach ($chain as $member) {
            if ($member->isBuiltin()) {
                continue;
            }
            foreach (array_keys($this->betterClass($member)->getConstants()) as $name) {
                $this->constantValue($member, $name);
            }
            foreach ($this->compositionOf($member) as [$classLike, $namespace]) {
                foreach (CompiledFile::properties($classLike) as [$name, , , $flags, $promoted]) {
                    if (!$promoted) {
                        $overlap = $this->overlap($member, 'property', $name);
                        if ($overlap !== null) {
                            throw $overlap;
                        }
                        $this->propertyDefault($member, $classLike, $namespace, $name, ($flags & Stmt\Class_::MODIFIER_STATIC) !== 0);
                    }
                }
            }
        }
        foreach ($class->getInterfaces() as $interface) {
            if (!$interface->isBuiltin()) {
                foreach (array_keys($this->betterClass($interface)->getConstants()) as $name) {
                    $this->constantValue($interface, $name);
                }
            }
        }
    }

    /**
     * The declaration of a class-like and the declarations of the traits it uses, recursively, each with
     * its namespace: what PHP copies into it.
     *
     * @return list<array{Stmt\ClassLike, string|null}>
     */
    public function compositionOf(ClassReflection $class): array
    {
        $parts = [];
        $seen = [];
        $pending = [$class];
        while (($next = array_shift($pending)) !== null) {
            if (isset($seen[strtolower($next->getName())]) || $next->isBuiltin()) {
                continue;
            }
            $seen[strtolower($next->getName())] = true;
            $parts[] = $this->declaration($next->getName(), $next->getFileName(), null);
            foreach ($next->getTraits() as $trait) {
                $pending[] = $trait;
            }
        }

        return $parts;
    }

    // ----- Backed enums -----

    /**
     * @return array<string, string> the classes the load touched, the enum included
     */
    private function loadTouching(ClassReflection $enum, bool $overApproximated): array
    {
        return $this->load($enum, $overApproximated)[1];
    }

    /**
     * The whole load of a backed enum: every case and every constant (its own, its interfaces' and its
     * traits'), each case of the backing type, no two cases with the same value.
     *
     * @return array{array<string, int|string>, array<string, string>}
     */
    private function load(ClassReflection $enum, bool $overApproximated): array
    {
        $key = strtolower($enum->getName());
        if (!isset($this->loads[$key])) {
            $this->loads[$key] = $this->computeLoad($enum);
        } else {
            $this->lookups->replay($this->loads[$key][3]);
        }
        [$accepted, $result, $touched] = $this->loads[$key];
        if (!$accepted) {
            throw $overApproximated ? $result->wrap('', false, true) : $result;
        }

        return [$result, $touched];
    }

    /**
     * @return array{bool, mixed, array<string, string>, Dependencies}
     */
    private function computeLoad(ClassReflection $enum): array
    {
        $touched = [];
        [$outcome, $dependencies] = $this->lookups->capture(function () use ($enum, &$touched): array {
            $backing = $this->backingType($enum);
            $values = [];
            $seen = [];
            $prefix = static fn (string $what, string $name): string => sprintf('Enum %s evaluates all its cases and constants when one is read, and its %s %s is refused: ', $enum->getDisplayName(), $what, $name);
            $native = $enum->getNativeReflection();
            try {
                // The cases come from the enum's own declaration: a case hides a constant of the same name
                // that an interface declares, which reflection lists in its place.
                $caseNames = $this->caseNames($enum);
                $members = array_fill_keys($caseNames, true);
                foreach ($native->getReflectionConstants() as $member) {
                    if (!$member->isEnumCase() && !in_array($member->getName(), $caseNames, true)) {
                        $members[$member->getName()] = false;
                    }
                }
                foreach ($members as $name => $isCase) {
                    $name = (string) $name;
                    if ($isCase) {
                        try {
                            [$value, $caseTouched] = $this->collect(fn (): mixed => $this->caseMember($enum, $name));
                            $touched += $caseTouched;
                        } catch (ConstantRefusal $refusal) {
                            throw $refusal->wrap($prefix('case', $name));
                        }
                        if (($backing === 'int' && !is_int($value)) || ($backing === 'string' && !is_string($value))) {
                            throw new ConstantRefusal(RefusalRule::BackingType, $prefix('case', $name) . sprintf(
                                'its value is %s, but the enum is backed by %s, so PHP throws a TypeError when it evaluates the enum. Fix the value or the backing type.',
                                PhpValues::describe($value),
                                $backing,
                            ));
                        }
                        $identity = PhpValues::canonical($value);
                        if (isset($seen[$identity])) {
                            throw new ConstantRefusal(RefusalRule::DuplicateCase, $prefix('case', $name) . sprintf(
                                'it has the same value as case %s, so PHP throws an Error when it evaluates the enum. Give each case its own value.',
                                $seen[$identity],
                            ));
                        }
                        $seen[$identity] = $name;
                        $values[$name] = $value;
                        continue;
                    }
                    try {
                        [, $constantTouched] = $this->collect(fn (): mixed => $this->constantValue($enum, $name));
                        $touched += $constantTouched;
                    } catch (ConstantRefusal $refusal) {
                        throw $refusal->wrap($prefix('constant', $name));
                    }
                }
            } catch (ConstantRefusal $refusal) {
                return [false, $refusal];
            }

            return [true, $values];
        });
        $touched[strtolower($enum->getName())] = $enum->getName();

        return [$outcome[0], $outcome[1], $touched, $dependencies];
    }

    /**
     * @return 'int'|'string'
     */
    public function backingType(ClassReflection $enum): string
    {
        $better = $this->betterClass($enum);
        $type = $better instanceof BetterEnum ? $better->getBackingType()->getName() : null;

        return $type === 'int' ? 'int' : 'string';
    }

    // ----- File check -----

    /**
     * @param array<string, string> $classes the classes the access reads, and those its evaluations touched
     */
    private function checkClosure(array $classes, LoadedFiles $loaded, string $origin): void
    {
        // A backed enum touched inside an initializer is loaded whole: PHP does it at its next use (conservative).
        $pending = array_values($classes);
        $all = [];
        while (($class = array_shift($pending)) !== null) {
            if (isset($all[strtolower($class)])) {
                continue;
            }
            $all[strtolower($class)] = $class;
            if (!$this->lookups->hasClass($class)) {
                continue;
            }
            $reflection = $this->lookups->getClass($class);
            if ($reflection->isBackedEnum() && !$reflection->isBuiltin() && strcasecmp($class, $origin) !== 0) {
                foreach ($this->loadTouching($reflection, true) as $more) {
                    $pending[] = $more;
                }
            }
        }
        $this->fileCheck()->closure(array_values($all), $loaded);
    }

    public function fileCheck(): FileCheck
    {
        return $this->fileCheck ??= new FileCheck($this, $this->lookups);
    }

    /**
     * The parse of a file, memoized by its contents.
     */
    public function file(string $path): CompiledFile|string
    {
        $key = LoadedFiles::key($path);
        $contents = $this->sources->contentsKey($path);
        $known = $this->files[$key] ?? null;
        if ($known !== null && $contents !== null && $known[0] === $contents) {
            $this->lookups->recordFile($path);
            unset($this->files[$key]);
            $this->files[$key] = $known;

            return $known[1];
        }
        $statements = $this->sources->tryParse($path);
        if (is_string($statements)) {
            $file = $statements;
        } else {
            $code = @file_get_contents($path);
            $file = $code === false ? sprintf('%s cannot be read', $path) : new CompiledFile($path, $statements, $code);
        }
        $this->files[$key] = [$contents, $file];
        while (count($this->files) > self::FILE_CAPACITY) {
            unset($this->files[array_key_first($this->files)]);
        }

        return $file;
    }

    /**
     * The single top-level-or-nested declaration of a class-like in its file, with its namespace.
     *
     * @return array{Stmt\ClassLike, string|null}
     */
    public function declaration(string $class, ?string $path, ?string $member): array
    {
        $display = ltrim($class, '\\');
        if ($path === null || $path === '') {
            throw $this->notFound($display, $member, '(no file)', 'the file cannot be read');
        }
        $file = $this->file($path);
        if (is_string($file)) {
            throw $this->notFound($display, $member, $path, 'the file cannot be read');
        }
        $declarations = $file->declarations($class);
        if (count($declarations) !== 1) {
            throw $this->notFound($display, $member, $path, count($declarations) === 0 ? 'the parse of that file has no such member' : sprintf('%s is declared more than once in that file', $display));
        }

        return [$declarations[0][0], $declarations[0][1]];
    }

    private function notFound(string $class, ?string $member, string $file, string $reason): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::DeclarationNotFound, sprintf(
            'The read of %s%s needs its declaration, which the extension cannot find in %s: %s. Declare %s once, unconditionally.',
            $class,
            $member === null ? '' : '::' . $member,
            $file,
            $reason,
            $class,
        ));
    }

    // ----- Composition -----

    /**
     * `trait-conflict` when the name, read from the class, has two sources in the composition of the
     * class or of one of its parents, at least one of them a trait.
     *
     * @param 'constant'|'property' $kind
     */
    public function overlap(ClassReflection $class, string $kind, string $name): ?ConstantRefusal
    {
        $key = strtolower($class->getName()) . "\0" . $kind . "\0" . $name;
        if (isset($this->overlaps[$key])) {
            $this->lookups->replay($this->overlaps[$key][1]);

            return $this->overlaps[$key][0];
        }
        [$refusal, $dependencies] = $this->lookups->capture(function () use ($class, $kind, $name): ?ConstantRefusal {
            for ($current = $class; $current !== null; $current = $current->getParentClass()) {
                foreach ($this->compositionNodes($current) as $part) {
                    $refusal = $this->overlapIn($part, $kind, $name);
                    if ($refusal !== null) {
                        return $refusal;
                    }
                }
            }

            return null;
        });
        $this->overlaps[$key] = [$refusal, $dependencies];

        return $refusal;
    }

    /**
     * @return list<ClassReflection> the class-like and the traits it uses, recursively
     */
    private function compositionNodes(ClassReflection $class): array
    {
        $parts = [$class];
        foreach ($class->getTraits(true) as $trait) {
            $parts[] = $trait;
        }

        return $parts;
    }

    /**
     * @param 'constant'|'property' $kind
     */
    public function overlapIn(ClassReflection $class, string $kind, string $name): ?ConstantRefusal
    {
        if ($class->isBuiltin()) {
            return null;
        }
        try {
            [$classLike] = $this->declaration($class->getName(), $class->getFileName(), null);
        } catch (ConstantRefusal) {
            return null;
        }
        $own = $kind === 'constant' ? CompiledFile::constantNames($classLike) : array_column(CompiledFile::properties($classLike), 0);
        $sources = [];
        if (in_array($name, $own, true)) {
            $sources[] = sprintf('%s itself', $class->getDisplayName());
        }
        foreach ($class->getTraits() as $trait) {
            if ($this->traitSupplies($trait, $kind, $name)) {
                $sources[] = 'the trait ' . $trait->getDisplayName();
            }
        }
        $parent = $class->getParentClass();
        if ($parent !== null && !$class->isTrait()) {
            $better = $this->betterClass($parent);
            $inherited = $kind === 'constant' ? $better->getConstant(self::named($name)) : ($better->hasProperty(self::named($name)) ? $better->getProperty(self::named($name)) : null);
            if ($inherited !== null && !$inherited->isPrivate()) {
                $sources[] = 'the parent class ' . $parent->getDisplayName();
            }
        }
        $fromTrait = array_filter($sources, static fn (string $source): bool => str_starts_with($source, 'the trait '));
        if (count($sources) < 2 || $fromTrait === []) {
            return null;
        }

        return new ConstantRefusal(RefusalRule::TraitConflict, sprintf(
            '%s gets the %s %s both from %s and from %s: when PHP composes %s from its traits, it evaluates and compares the two definitions and stops with a fatal error if they differ, and when one comes from the parent class, PHP 8.3 keeps the parent\'s definition and PHP 8.5 the trait\'s. Declare %s in one place.',
            $class->getDisplayName(),
            $kind,
            $kind === 'property' ? '$' . $name : $name,
            $sources[0],
            $sources[1],
            $class->getDisplayName(),
            $name,
        ));
    }

    private function traitSupplies(ClassReflection $trait, string $kind, string $name): bool
    {
        if ($trait->isBuiltin()) {
            return false;
        }
        try {
            [$classLike] = $this->declaration($trait->getName(), $trait->getFileName(), null);
        } catch (ConstantRefusal) {
            return true;
        }
        $own = $kind === 'constant' ? CompiledFile::constantNames($classLike) : array_column(CompiledFile::properties($classLike), 0);
        if (in_array($name, $own, true)) {
            return true;
        }
        foreach ($trait->getTraits() as $inner) {
            if ($this->traitSupplies($inner, $kind, $name)) {
                return true;
            }
        }

        return false;
    }

    // ----- Helpers -----

    private function scopeOf(ClassReflection $class, ?string $namespace): EvaluationScope
    {
        return new EvaluationScope($class->getName(), $class->getParentClass()?->getName(), $namespace);
    }

    public function isCase(ClassReflection $class, string $name): bool
    {
        $better = $this->betterClass($class);

        return $better instanceof BetterEnum && $better->hasCase(self::named($name));
    }

    /**
     * Whether the case is an instance of the class, null when the class cannot be found.
     */
    public function isA(EnumCaseValue $case, string $type): ?bool
    {
        if (!$this->lookups->hasClass($type)) {
            return null;
        }

        return $this->lookups->getClass($case->enum)->is($this->lookups->getClass($type)->getName());
    }

    private function visible(EvaluationScope $scope, string $owner, bool $private): bool
    {
        if ($scope->class === null) {
            return false;
        }
        if (strcasecmp($scope->class, $owner) === 0) {
            return true;
        }
        if ($private) {
            return false;
        }
        $here = $this->lookups->getClass($scope->class);
        $there = $this->lookups->getClass($owner);

        return $here->isSubclassOfClass($there) || $there->isSubclassOfClass($here);
    }

    private function checkDeprecated(ClassReflection $class, string $name): void
    {
        if ($this->phpDoc) {
            return;
        }
        $better = $this->betterClass($class);
        if ($better instanceof BetterEnum && $better->hasCase(self::named($name))) {
            $case = $better->getCase(self::named($name));
            $attributes = $case === null ? [] : array_map(static fn ($attribute): string => $attribute->getName(), $case->getAttributes());
            if (DeprecatedAttribute::among($attributes)) {
                throw new ConstantRefusal(RefusalRule::Deprecated, sprintf('Enum case %s::%s is deprecated: reading it triggers a deprecation notice, which runs the error handler. Use a case that is not deprecated.', $class->getDisplayName(), $name));
            }

            return;
        }
        $constant = $better->getConstant(self::named($name));
        if ($constant !== null && DeprecatedAttribute::among(array_map(static fn ($attribute): string => $attribute->getName(), $constant->getAttributes()))) {
            $owner = $constant->getDeclaringClass()->isTrait() ? $constant->getImplementingClass() : $constant->getDeclaringClass();
            throw new ConstantRefusal(RefusalRule::Deprecated, sprintf('Constant %s::%s is deprecated: reading it triggers a deprecation notice, which runs the error handler. Read a constant that is not deprecated, or write its value as a literal.', $this->lookups->getClass($owner->getName())->getDisplayName(), $name));
        }
    }

    public function betterClass(ClassReflection $class): BetterClass
    {
        return $class->getNativeReflection()->getBetterReflection();
    }

    private function requireClass(string $class, string $subject): ClassReflection
    {
        if (!$this->lookups->hasClass($class)) {
            throw new ConstantRefusal(RefusalRule::Unresolved, sprintf('%s cannot be resolved, so PHP throws an Error. Fix the name, or let PHPStan see the file that declares it.', $subject));
        }

        return $this->lookups->getClass($class);
    }

    /**
     * @return non-empty-string
     */
    private static function named(string $name): string
    {
        if ($name === '') {
            throw PhpValues::unexpected('A member', 'its name is empty');
        }

        return $name;
    }

    private static function unresolved(string $subject, string $class, string $name): ConstantRefusal
    {
        return new ConstantRefusal(RefusalRule::Unresolved, sprintf(
            '%s reads %s::%s, which cannot be resolved, so PHP throws an Error. Fix the name, or let PHPStan see the file that declares it.',
            $subject,
            $class,
            $name,
        ));
    }

    /**
     * Turns any throwable other than a refusal into a `host-unexpected` refusal: fail closed. A failed
     * bug check ({@see InvariantViolation}) is not a refusal and goes through.
     *
     * @template T
     * @param callable(): T $compute
     * @return T
     */
    private function guarded(callable $compute): mixed
    {
        try {
            return $compute();
        } catch (InvariantViolation $violation) {
            throw $violation;
        } catch (ConstantRefusal $refusal) {
            self::$coverage[$refusal->rule->value] = (self::$coverage[$refusal->rule->value] ?? 0) + 1;
            throw $refusal;
        } catch (Throwable $unexpected) {
            throw PhpValues::unexpected('The constant', $unexpected->getMessage());
        }
    }
}

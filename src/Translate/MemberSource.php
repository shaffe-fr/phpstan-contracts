<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpParser\Node\Expr\ClassConstFetch;

/**
 * What {@see InitializerInterpreter} asks of the program: the members an initializer fetches, which
 * {@see ConstantEvaluator} resolves, checks and evaluates in turn.
 */
interface MemberSource
{
    /**
     * The value of `K::NAME` fetched from an initializer: the stored value of a constant, or an
     * {@see EnumCaseValue} for a case.
     *
     * @throws ConstantRefusal
     */
    public function fetch(EvaluationScope $scope, ClassConstFetch $fetch, string $subject): mixed;

    /**
     * `->value` of a case read inside an initializer.
     *
     * @throws ConstantRefusal
     */
    public function caseValue(EnumCaseValue $case, string $subject): int|string;

    /**
     * Whether a namespaced constant of that fully qualified name exists, which an unqualified name reads
     * instead of the built-in one, or any fully qualified constant name.
     */
    public function hasNamespacedConstant(string $name): bool;

    /**
     * Whether a global constant of that name, other than one built into PHP or an extension, exists.
     */
    public function hasUserConstant(string $name, ?string $namespace): bool;

    /**
     * The value of a modelled platform constant ({@see PlatformConstants}) on the platform of the encoding
     * in progress, through {@see Lookups::platformConstant()}, which records the read.
     */
    public function platformConstant(string $name): string;
}

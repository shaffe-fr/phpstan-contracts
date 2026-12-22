<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Contract\MethodContract;
use PhpstanContracts\Exception\LoopStateChanged;
use PhpstanContracts\Exception\VariableTypeFound;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PhpstanContracts\Smt\Term;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\VerbosityLevel;

/**
 * Turns one annotated method into an {@see Encoding}: parameters become
 * constants bounded by their PHPStan types, the body becomes SSA definitions,
 * and the contract clauses become assumptions and goals.
 */
final class MethodEncoder
{
    public function __construct(
        private readonly EnumRegistry $enums,
        private readonly TypeMapper $types,
        private readonly DomainBuilder $domains,
        private readonly Lookups $lookups,
        private readonly ContractReader $contracts,
        private readonly SourceFiles $sources,
        private readonly PhpDocReads $phpDocs,
        private readonly int $loopUnroll = 10,
        private readonly int $maxLoopUnroll = 100,
    ) {
    }

    /**
     * The encoding that unrolls every loop, with the one for lists of any length when a loop has no bound.
     */
    public function encode(InClassMethodNode $node, Scope $scope, MethodContract $contract): Encoding
    {
        $nulls = new NullVariables();
        $encoding = $this->encodeWithTypes($node, $scope, $contract, null, $nulls);
        if ($encoding->hasUnboundedLoop) {
            $encoding->anyLength = $this->encodeAnyLength($node, $scope, $contract, $nulls);
        }

        return $encoding;
    }

    /**
     * Encodes the method again each time the type of a variable that starts as null is found.
     */
    private function encodeWithTypes(InClassMethodNode $node, Scope $scope, MethodContract $contract, ?Induction $induction, NullVariables $nulls): Encoding
    {
        for ($attempt = 0; $attempt < NullVariables::MAX_ENCODINGS; ++$attempt) {
            $nulls->restart();
            $induction?->restart();
            try {
                return $this->encodeOnce($node, $scope, $contract, $induction, $nulls);
            } catch (VariableTypeFound) {
                continue;
            }
        }

        throw new VerificationRejected(sprintf('More than %d variables start as null; split the method.', NullVariables::MAX_ENCODINGS - 1), $node->getOriginalNode()->getStartLine());
    }

    private function encodeAnyLength(InClassMethodNode $node, Scope $scope, MethodContract $contract, NullVariables $nulls): ?Encoding
    {
        $induction = new Induction();
        for ($attempt = 0; $attempt < Induction::MAX_ENCODINGS; ++$attempt) {
            try {
                return $this->encodeWithTypes($node, $scope, $contract, $induction, $nulls);
            } catch (LoopStateChanged) {
                continue;
            } catch (VerificationRejected) {
                // The unrolled encoding was accepted: it reports what it can say about the method.
                return null;
            }
        }

        return null;
    }

    private function encodeOnce(InClassMethodNode $node, Scope $scope, MethodContract $contract, ?Induction $induction, NullVariables $nulls): Encoding
    {
        $method = $node->getOriginalNode();
        $encoding = new Encoding($induction, $nulls);
        $encoding->setPhpVersions(...self::phpVersions($scope));
        // PHP has compiled the files of the verified class and its ancestors, and declared those classes.
        $loaded = LoadedFiles::of($scope->getClassReflection());

        if (StatementTranslator::isGenerator($method->stmts ?? [])) {
            throw new VerificationRejected(StatementTranslator::GENERATOR_REFUSAL, $method->getStartLine());
        }

        /** @var array<string, Term> $entry */
        $entry = [];
        /** @var list<Sort> $signature */
        $signature = [];

        $declaringClass = $scope->getClassReflection();
        if ($declaringClass !== null) {
            // Its parents and traits can be in other files, and so can the constants and aliases its PHPDoc names.
            $this->phpDocs->record($declaringClass, $method->getStartLine(), $method->name->toString());
        }
        $thisRefusal = $method->isStatic()
            ? 'There is no $this in a static method.'
            : 'Object state ($this) is not part of the verified subset yet.';

        $statelessThis = null;

        // `$this` is an implicit first parameter: its modelled properties are public readonly
        // and cannot change during the call, and reading any other property is rejected. It
        // is declared only when used, so that the counterexamples of other instance methods
        // stay as they are.
        if (!$method->isStatic() && $declaringClass !== null && $this->usesThis($method, $contract)) {
            try {
                $thisSpec = $this->types->mapClass($declaringClass->getName(), $method->getStartLine());
            } catch (VerificationRejected $notData) {
                $thisSpec = null;
                $state = self::firstInstanceProperty($declaringClass);
                if ($state === null) {
                    // No state: `$this` is a value that can only be the receiver of a call, whose
                    // dispatch MethodInliner checks like the one of any other call.
                    $statelessThis = $declaringClass->getName();
                    $thisRefusal = self::statelessRefusal($statelessThis);
                } else {
                    $thisRefusal = sprintf(
                        'Object state ($this) is only part of the verified subset in enums, readonly data classes and classes without instance properties. Class %s has the instance property $%s, so $this has state. It cannot be modelled as data: %s',
                        $declaringClass->getDisplayName(),
                        $state,
                        $notData->getMessage(),
                    );
                }
            }

            if ($thisSpec !== null) {
                $term = $encoding->declareInput('this', $thisSpec->sort);
                $encoding->assert($this->domains->constraint($thisSpec, $term, true));
                $encoding->registerInput($term, $thisSpec);
                $this->registerMaps($encoding, $thisSpec, $term, Smt::bool(true));
                $signature[] = $thisSpec->sort;
                $entry['this'] = $term;
            }
        }

        foreach ($method->params as $param) {
            if (!$param->var instanceof Variable || !is_string($param->var->name)) {
                throw new VerificationRejected('Unsupported parameter.', $param->getStartLine());
            }
            if ($param->variadic || $param->byRef) {
                throw new VerificationRejected('Variadic and by-reference parameters are not supported.', $param->getStartLine());
            }

            $name = $param->var->name;
            if ($name === 'result') {
                throw new VerificationRejected('The parameter name $result is reserved for #[Ensures].', $param->getStartLine(), 'contracts.invalidContract');
            }

            $spec = $this->types->map($scope->getVariableType($name), $param->getStartLine(), true);
            $this->rejectPhpDocFloat($node, $name, $spec->sort, $param->getStartLine());
            $term = $encoding->declareInput($name, $spec->sort);
            $encoding->assert($this->domains->constraint($spec, $term, true));
            $encoding->registerInput($term, $spec);
            $this->registerMaps($encoding, $spec, $term, Smt::bool(true));
            $signature[] = $spec->sort;

            $entry[$name] = $term;
        }

        $returnLine = ($method->returnType ?? $method)->getStartLine();
        $returnType = $node->getMethodReflection()->getOnlyVariant()->getReturnType();
        $resultSpec = $this->types->map($returnType, $returnLine);
        $signature[] = $resultSpec->sort;
        $result = $encoding->declareResult($resultSpec->sort);

        $classes = new ClassNameResolver($this->lookups, $scope->getNamespace(), ClassNameResolver::classesOf($signature), $declaringClass);

        $methodReflection = $node->getMethodReflection();
        $inliner = new MethodInliner(
            $encoding,
            $this->types,
            $this->enums,
            $this->lookups,
            $this->sources,
            $this->phpDocs,
            $loaded,
            $this->contracts,
            [sprintf('%s::%s()', $methodReflection->getDeclaringClass()->getDisplayName(), $methodReflection->getName())],
            $this->loopUnroll,
            $this->maxLoopUnroll,
        );

        // A precondition that checks for null tells the clauses after it, the body and the
        // postconditions that the value is not null, just like an `if` would.
        // The bounds that all() and count_if() expand to in the contracts, the same as for a foreach in the body.
        $contractBounds = LoopBounds::of($contract->requires, $this->translator($encoding, $classes, true, null, $thisRefusal, $loaded, $inliner, $statelessThis), $this->loopUnroll, $this->maxLoopUnroll);
        $view = $entry;
        foreach ($contract->requires as $clause) {
            $contractExpressions = $this->translator($encoding, $classes, true, $clause->line, $thisRefusal, $loaded, $inliner, $statelessThis)->withLoopBounds($contractBounds);
            $encoding->assert($contractExpressions->translateBoolean($clause->expression, $view, Smt::bool(true)));
            $view = $contractExpressions->narrow($clause->expression, true, $view);
        }

        $encoding->endAssumptions();

        // The conditions of `#[Throws]` are about the inputs on entry, like a precondition.
        $declaredThrows = [];
        foreach ($contract->throws as $throws) {
            if (!$this->lookups->hasClass($throws->class)) {
                throw new VerificationRejected(sprintf('Cannot resolve class %s in #[Throws]; write its fully qualified name.', $throws->class), $throws->line, 'contracts.invalidContract');
            }
            $thrown = $this->lookups->getClass($throws->class);
            if (!$thrown->implementsInterface(\Throwable::class) && $thrown->getName() !== \Throwable::class) {
                throw new VerificationRejected(sprintf('%s is not a Throwable class.', $thrown->getDisplayName()), $throws->line, 'contracts.invalidContract');
            }
            $when = $throws->when === null
                ? Smt::bool(true)
                : $this->translator($encoding, $classes, true, $throws->line, $thisRefusal, $loaded, $inliner, $statelessThis)->withLoopBounds($contractBounds)->translateBoolean($throws->when->expression, $view, Smt::bool(true));
            $declaredThrows[] = [$thrown->getName(), $encoding->define('throws', $when), $throws];
        }
        $policy = new ThrowPolicy(array_map(fn (array $declared): array => [
            $declared[0],
            $declared[2]->when === null ? null : $declared[1],
            $this->describeThrows($declared[0], $declared[2]->when?->source),
        ], $declaredThrows));

        $body = new ExpressionTranslator($encoding, $this->types, $this->enums, $classes, $this->lookups, $loaded, false, null, $thisRefusal, $inliner, [], $policy, $statelessThis);
        $loopBounds = LoopBounds::of($contract->requires, $body, $this->loopUnroll, $this->maxLoopUnroll);
        $statements = new StatementTranslator($body, $encoding, $resultSpec->sort, $loopBounds, $entry);
        $final = $statements->executeMethod($method->stmts ?? [], (new State($entry, Smt::bool(true)))->withView($view));

        if (!$final->reached->isFalse()) {
            $encoding->addObligation(new Obligation(
                ObligationKind::MissingReturn,
                $method->getEndLine(),
                '',
                $final->reached,
                Smt::bool(false),
            ));
        }

        try {
            $returnTypeGoal = $this->domains->constraint($resultSpec, $result, false);
        } catch (VerificationRejected $refused) {
            throw new VerificationRejected($refused->getMessage(), $returnLine, $refused->identifier);
        }
        $returnCondition = $encoding->anyReturn();
        if (!$returnTypeGoal->isTrue() && !$returnCondition->isFalse()) {
            $encoding->returnTypeCheck = new Obligation(
                ObligationKind::ReturnType,
                $returnLine,
                $resultSpec->description,
                $returnCondition,
                $returnTypeGoal,
            );
        }

        // A postcondition is about the paths that return. Without a throw, every path does, except the one that ends an
        // arbitrary iteration of a loop.
        $partial = $policy->anyThrow() || $induction !== null;
        $postconditionEnv = [...$view, 'result' => $result];
        foreach ($contract->ensures as $clause) {
            $contractExpressions = $this->translator($encoding, $classes, true, $clause->line, $thisRefusal, $loaded, $inliner, $statelessThis)->withLoopBounds($contractBounds);
            $term = $contractExpressions->translateBoolean($clause->expression, $postconditionEnv, $partial ? $returnCondition : Smt::bool(true));
            $encoding->ensures[] = new EnsuresCheck(
                $clause->source,
                $clause->line,
                $partial ? Smt::implies($returnCondition, $term) : $term,
            );
        }

        // `when` holds, so the method must throw: a return there breaks the declaration.
        foreach ($declaredThrows as [$class, $when, $throws]) {
            if ($throws->when !== null && !$returnCondition->isFalse()) {
                $encoding->throwsChecks[] = new ThrowsCheck(
                    $this->displayName($class),
                    $throws->when->source,
                    $throws->line,
                    Smt::all($returnCondition, $when),
                );
            }
        }

        return $encoding;
    }

    /**
     * Tells the encoding which terms of an input are maps, with their type, so that the link between the keys
     * and the positions, and the domain of the keys and values, hold at every key that the method mentions
     * (see {@see MapKeys}). A map inside a data class, a shape, a nullable or a union is one only where the
     * value around it is that member, which `$guard` says.
     */
    private function registerMaps(Encoding $encoding, VarSpec $spec, Term $term, Term $guard): void
    {
        if (!self::holdsMap($spec)) {
            return;
        }

        switch ($spec->sort->kind) {
            case SortKind::Map:
                $encoding->registerMap($term, $spec, $guard);
                break;
            case SortKind::Nullable:
                if ($spec->inner !== null) {
                    $this->registerMaps($encoding, $spec->inner, Smt::unwrap($term), Smt::all($guard, Smt::not(Smt::isNone($term))));
                }
                break;
            case SortKind::Record:
                foreach ($spec->fields as $name => $field) {
                    $this->registerMaps($encoding, $field, Smt::field($term, (string) $name), $guard);
                }
                break;
            case SortKind::Shape:
                foreach ($spec->fields as $name => $field) {
                    $this->registerMaps($encoding, $field, Smt::shapeField($term, (string) $name), $guard);
                }
                break;
            case SortKind::Union:
                foreach ($spec->members as $position => $member) {
                    $this->registerMaps($encoding, $member, Smt::unionPayload($term, $position), Smt::all($guard, Smt::unionIs($term, $position)));
                }
                break;
            default:
                break;
        }
    }

    private static function holdsMap(VarSpec $spec): bool
    {
        if ($spec->sort->isMap()) {
            return true;
        }
        if ($spec->inner !== null && self::holdsMap($spec->inner)) {
            return true;
        }
        foreach ([...array_values($spec->fields), ...$spec->members] as $part) {
            if (self::holdsMap($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHP converts an int argument to float by the native type only: for a parameter typed
     * `float` in PHPDoc alone, which PHPStan lets callers pass an int to, the int stays an int.
     */
    private function rejectPhpDocFloat(InClassMethodNode $node, string $name, Sort $sort, int $line): void
    {
        if (!TypeMapper::acceptsIntAsFloat($sort)) {
            return;
        }

        foreach ($node->getMethodReflection()->getOnlyVariant()->getParameters() as $parameter) {
            if ($parameter->getName() !== $name) {
                continue;
            }
            $native = $parameter->getNativeType();
            if (!$this->types->convertsToFloat($native)) {
                throw new VerificationRejected(sprintf(
                    'Parameter $%s has the PHPDoc type %s but the native type %s, which is what PHP converts its argument to: an int argument stays an int. Declare %s in the signature.',
                    $name,
                    $parameter->getType()->describe(VerbosityLevel::typeOnly()),
                    $native->describe(VerbosityLevel::typeOnly()),
                    ($sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort)->describe(),
                ), $line);
            }
        }
    }

    private function describeThrows(string $class, ?string $when): string
    {
        return $when === null
            ? sprintf('#[Throws(%s::class)]', $this->displayName($class))
            : sprintf('#[Throws(%s::class, when: \'%s\')]', $this->displayName($class), $when);
    }

    private function displayName(string $class): string
    {
        return $this->lookups->getClass($class)->getDisplayName();
    }

    private function translator(Encoding $encoding, ClassNameResolver $classes, bool $isContract, ?int $line, string $thisRefusal, LoadedFiles $loaded, MethodInliner $inliner, ?string $statelessThis): ExpressionTranslator
    {
        return new ExpressionTranslator($encoding, $this->types, $this->enums, $classes, $this->lookups, $loaded, $isContract, $line, $thisRefusal, $inliner, [], null, $statelessThis);
    }

    public static function statelessRefusal(string $class): string
    {
        return sprintf(
            'Class %s has no instance property, so $this has no state to model: use it only as the receiver of a call, such as $this->helper(). Comparing it, passing it as an argument and reading a property of it are not supported.',
            $class,
        );
    }

    /**
     * The PHP versions the code can run on, as PHPStan reads them from its phpVersion parameter or the php
     * constraint of composer.json.
     *
     * @return array{int|null, int|null}
     */
    private static function phpVersions(Scope $scope): array
    {
        $type = $scope->getPhpVersion()->getType();
        if ($type instanceof IntegerRangeType) {
            return [$type->getMin(), $type->getMax()];
        }
        $values = array_filter($type->getConstantScalarValues(), is_int(...));
        if ($values === []) {
            return [null, null];
        }

        return [min($values), max($values)];
    }

    /**
     * The first instance property the class holds, of any visibility, inherited and from a
     * trait included: a private property of a parent class is state too. Static properties are
     * not part of an object.
     */
    private static function firstInstanceProperty(ClassReflection $class): ?string
    {
        for ($native = $class->getNativeReflection(); $native !== false; $native = $native->getParentClass()) {
            foreach ($native->getProperties() as $property) {
                if (!$property->isStatic()) {
                    return $property->getName();
                }
            }
        }

        return null;
    }

    private function usesThis(ClassMethod $method, MethodContract $contract): bool
    {
        $nodes = $method->stmts ?? [];
        foreach ([...$contract->requires, ...$contract->ensures, ...array_filter(array_map(static fn ($throws) => $throws->when, $contract->throws))] as $clause) {
            $nodes[] = $clause->expression;
        }

        return (new NodeFinder())->findFirst(
            $nodes,
            static fn (Node $node): bool => $node instanceof Variable && $node->name === 'this',
        ) !== null;
    }
}

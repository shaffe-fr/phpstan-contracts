<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Attribute\Requires;
use PhpstanContracts\Attribute\Throws;
use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Exception\InliningLimitExceeded;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\Term;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;

/**
 * A call to a method is translated by translating the body of the callee, with its
 * parameters bound to the arguments and `$this` to the receiver. The proof then sees
 * exactly what the callee computes, with its own safety checks under the path that
 * reaches the call, and its `#[Requires]` become obligations of the caller.
 *
 * The callee can be declared in any file on disk. The proof declares every file it
 * read to PHPStan's result cache (see {@see Lookups}), so it is redone whenever the
 * body of a callee changes, even though the signatures that PHPStan follows do not.
 *
 * One instance per verified method, shared by the translators of every nested call.
 */
final class MethodInliner
{
    /** Nested calls below the verified method. */
    public const MAX_DEPTH = 16;

    /** Bodies inlined for one verified method, a method counted once per call that reaches it. */
    public const MAX_CALLS = 256;

    private int $inlined = 0;

    /**
     * @param list<string> $stack the methods being translated, outermost first
     */
    public function __construct(
        private readonly Encoding $encoding,
        private readonly TypeMapper $types,
        private readonly EnumRegistry $enums,
        private readonly Lookups $lookups,
        private readonly SourceFiles $sources,
        private readonly PhpDocReads $phpDocs,
        private readonly LoadedFiles $loaded,
        private readonly ContractReader $contracts,
        private array $stack,
        private readonly int $loopUnroll = 10,
        private readonly int $maxLoopUnroll = 100,
    ) {
    }

    /**
     * @param array<Node> $arguments
     * @param array<string, Term> $env the caller's environment, for the arguments
     * @param Term|null $receiver the object of an instance call, null for a static call
     * @param string|null $statelessThis the class of `$this` in `$this->m()` when it has no state, in which case there is no receiver term
     * @param bool $lateStatic whether the call is `static::m()`, which PHP looks up in the called class
     * @param bool $tail whether the call is the whole value of the caller's statement, where it may throw
     */
    public function inline(
        ExpressionTranslator $caller,
        ?ClassReflection $callerScope,
        Expr $call,
        int $line,
        string $className,
        string $methodName,
        ?Term $receiver,
        bool $lateStatic,
        array $arguments,
        array $env,
        Term $pc,
        bool $tail,
        ?string $statelessThis = null,
    ): Term {
        $onAnObject = $receiver !== null || $statelessThis !== null;
        if (!$this->lookups->hasClass($className)) {
            throw new VerificationRejected(sprintf('Class %s cannot be resolved.', $className), $line);
        }
        $class = $this->lookups->getClass($className);
        if (!$class->hasNativeMethod($methodName)) {
            throw new VerificationRejected(sprintf('%s has no method %s().', $class->getDisplayName(), $methodName), $line);
        }

        $method = $class->getNativeMethod($methodName);
        $called = $class;

        // `$x->m()` from a class S runs the private S::m() when $x is an instance of a
        // subclass of S, even if the subclass declares a public m(): PHP flags a method
        // that redeclares a private one, and then picks the private method of the
        // calling scope (zend_get_parent_private_method). Static calls do not do this.
        if (
            $onAnObject
            && $callerScope !== null
            && $class->getName() !== $callerScope->getName()
            && $class->isSubclassOfClass($callerScope)
            && $callerScope->hasNativeMethod($methodName)
        ) {
            $scoped = $callerScope->getNativeMethod($methodName);
            if ($scoped->isPrivate() && $scoped->getDeclaringClass()->getName() === $callerScope->getName()) {
                $class = $callerScope;
                $method = $scoped;
            }
        }

        $owner = $method->getDeclaringClass();
        // The PHPDoc types of its parameters and return value can name constants and aliases of other classes.
        $this->phpDocs->record($owner, $line, $method->getName());
        $label = sprintf('%s::%s()', $owner->getDisplayName(), $method->getName());

        $this->checkCallable($class, $method, $owner, $callerScope, $label, $onAnObject, $lateStatic, $line);
        $node = $this->findBody($called, $owner, $method, $label, $line);

        if (in_array($label, $this->stack, true)) {
            throw new VerificationRejected(sprintf('Recursive calls are not supported: %s is already being translated.', $label), $line);
        }
        $this->checkLimits($label, $line);
        if (!$onAnObject) {
            // A static call makes PHP load the class, its ancestors, interfaces and traits; an object's class is loaded already.
            try {
                $this->enums->evaluator()->classLoad($called->getName(), $this->loaded);
            } catch (ConstantRefusal $refusal) {
                throw new VerificationRejected(sprintf('The call to %s cannot be verified: %s', $label, $refusal->getMessage()), $line);
            }
        }

        $parameters = $this->parameterSorts($method, $label, $line);
        $values = $this->bindArguments($caller, $call, $arguments, $parameters, $label, $line, $env, $pc);

        // A throw in the callee leaves the verified method too: it is checked against the
        // verified method's #[Throws], and the caller's statement stops the paths that threw.
        $callerPolicy = $caller->throwPolicy();
        $policy = $callerPolicy?->forCall();

        $this->stack[] = $label;
        try {
            $loopsBefore = $this->encoding->induction?->loops();
            [$result, $returned] = $this->translateBody($owner, $method, $node, $parameters, $values, $receiver, $statelessThis, $label, $line, $pc, $policy);
            if ($this->encoding->induction?->loops() !== $loopsBefore) {
                $caller->recordUnfinished(Smt::all($pc, Smt::not($returned)));
            }
        } catch (InliningLimitExceeded $exceeded) {
            // Its message already names the whole chain, from the outermost call.
            throw $exceeded;
        } catch (VerificationRejected $rejected) {
            throw new VerificationRejected(
                sprintf('The call to %s cannot be verified: %s', $label, $rejected->getMessage()),
                $line,
                $rejected->identifier,
                $rejected->offersPlatformHint,
            );
        } finally {
            array_pop($this->stack);
        }

        if ($policy !== null && $policy->anyThrow()) {
            // Elsewhere the rest of the caller's expression would be computed with no value.
            // Decided by the translation, before the solver runs: even a throw that the
            // caller's path makes dead needs the tail position.
            if (!$tail) {
                throw new VerificationRejected(sprintf(
                    'The call to %s can throw, which is only supported where the call is the whole value of a return or an assignment: assign its result to a variable first, such as $value = %s;',
                    $label,
                    self::asWritten($call),
                ), $line);
            }
            $callerPolicy->record($policy->thrown());
        }

        return $result;
    }

    /**
     * The call printed with its names as the source writes them, not as they resolve.
     */
    private static function asWritten(Expr $call): string
    {
        $copy = (new NodeTraverser(new CloningVisitor()))->traverse([$call]);
        $copy = (new NodeTraverser(new class extends NodeVisitorAbstract {
            public function leaveNode(Node $node): ?Node
            {
                $original = $node->getAttribute('originalName');

                return $node instanceof Name && $original instanceof Name ? $original : null;
            }
        }))->traverse($copy);

        $printed = $copy[0] ?? $call;

        return (new Standard())->prettyPrintExpr($printed instanceof Expr ? $printed : $call);
    }

    /**
     * The arguments of a static factory that builds a thrown exception: translated in the
     * caller's context, so that their own obligations apply, and checked against the
     * parameters with the coercions of an inlined call. The body of the factory is not
     * read, and so nothing else of it is known.
     *
     * @param array<Node> $arguments
     * @param array<string, Term> $env
     */
    public function bindFactoryArguments(
        ExpressionTranslator $caller,
        Expr $call,
        ExtendedMethodReflection $method,
        array $arguments,
        array $env,
        Term $pc,
        int $line,
    ): void {
        $label = sprintf('%s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName());
        $native = $method->getDeclaringClass()->getNativeReflection()->getMethod($method->getName());

        // A contract of the factory would be neither checked at this call nor assumed.
        foreach ([Requires::class, Throws::class, 'Deprecated'] as $attribute) {
            if ($native->getAttributes($attribute) !== []) {
                throw new VerificationRejected(sprintf(
                    '%s carries #[%s]: the body of an exception factory is not inspected, so a precondition would not be checked at this call, and a factory that throws or triggers a deprecation does not return the exception that the proof assumes. Build the exception with `new`, or remove the attribute.',
                    $label,
                    basename(str_replace("\\", "/", $attribute)),
                ), $line);
            }
        }

        $parameters = $this->parameterSorts($method, $label, $line);
        $values = $this->bindArguments($caller, $call, $arguments, $parameters, $label, $line, $env, $pc);
        foreach ($native->getParameters() as $parameter) {
            if (!isset($values[$parameter->getName()]) && !$parameter->isOptional()) {
                throw new VerificationRejected(sprintf('Every parameter of %s without a default value needs an argument.', $label), $line);
            }
        }
    }

    private function checkCallable(
        ClassReflection $class,
        ExtendedMethodReflection $method,
        ClassReflection $owner,
        ?ClassReflection $callerScope,
        string $label,
        bool $onAnObject,
        bool $lateStatic,
        int $line,
    ): void {
        if (!$onAnObject && !$method->isStatic()) {
            throw new VerificationRejected(sprintf('%s is an instance method; call it on the object, such as $this->%s().', $label, $method->getName()), $line);
        }

        // `$x->m()` and `static::m()` run the method of the runtime class, which can be a subclass.
        // A private method cannot be final: a subclass can always declare one of the same name.
        $finalClass = $class->isEnum() || $class->isFinalByKeyword();
        $finalMethod = $method->isFinalByKeyword()->yes() && !$method->isPrivate();

        if ($onAnObject && !$finalClass && !$finalMethod && !$method->isPrivate()) {
            // A private method is the one of the calling scope, see inline().
            throw new VerificationRejected(sprintf(
                '%s can be overridden: %s is not final, so a subclass can replace the method. Make the class or the method final, or the method private.',
                $label,
                $class->getDisplayName(),
            ), $line);
        }
        if ($lateStatic && !$finalClass && !$finalMethod) {
            // `static::m()` looks the name up in the called class, whose own m() wins even over a private one.
            throw new VerificationRejected(sprintf(
                '%s can be overridden: %s is not final, so a subclass can declare its own %s(), which static:: calls instead%s. Use self::, or make the class or the method final.',
                $label,
                $class->getDisplayName(),
                $method->getName(),
                $method->isPrivate() ? ', even though this one is private' : '',
            ), $line);
        }

        // PHPStan reports an inaccessible method too, but a proof must not rest on a call that throws.
        $accessible = $method->isPublic()
            || ($callerScope !== null && ($method->isPrivate()
                ? $callerScope->getName() === $owner->getName()
                : $callerScope->getName() === $owner->getName() || $callerScope->isSubclassOfClass($owner) || $owner->isSubclassOfClass($callerScope)));
        if (!$accessible) {
            throw new VerificationRejected(sprintf('%s is not accessible here.', $label), $line);
        }
    }

    /**
     * Each call is translated by translating the body of the callee, so a chain of helpers
     * that each call several others grows exponentially: these bounds keep a run from hanging
     * on the translation.
     */
    private function checkLimits(string $label, int $line): void
    {
        $chain = implode(' -> ', [...$this->stack, $label]);
        $outermost = $this->stack[1] ?? $label;

        if (count($this->stack) > self::MAX_DEPTH) {
            throw new InliningLimitExceeded(sprintf(
                'The call to %s cannot be verified: the chain of calls %s is deeper than %d calls, the limit for translating the body of each called method in place. Call a method with a shorter chain of calls, or split the rule into smaller verified methods.',
                $outermost,
                $chain,
                self::MAX_DEPTH,
            ), $line);
        }
        if (++$this->inlined > self::MAX_CALLS) {
            throw new InliningLimitExceeded(sprintf(
                'The call to %s cannot be verified: %s would translate more than %d bodies of called methods, counting a method once per call that reaches it (this call is reached through %s). Split the rule into smaller verified methods, or call fewer helpers from it.',
                $outermost,
                $this->stack[0] ?? $label,
                self::MAX_CALLS,
                $chain,
            ), $line);
        }
    }

    /**
     * @param ClassReflection $called the class named in the call or of the receiver, whose ancestors include the owner
     */
    private function findBody(ClassReflection $called, ClassReflection $owner, ExtendedMethodReflection $method, string $label, int $line): ClassMethod
    {
        if ($owner->isEnum() && strcasecmp($method->getName(), 'cases') === 0) {
            throw new VerificationRejected(self::casesRefusal($owner), $line);
        }

        $nativeClass = $owner->getNativeReflection();
        $file = $nativeClass->getMethod($method->getName())->getFileName();
        if ($file === false) {
            throw new VerificationRejected(sprintf('%s is built into PHP or an extension, so there is no body to translate.', $label), $line);
        }
        if (!is_file($file)) {
            throw new VerificationRejected(sprintf(
                '%s is declared in %s, which is not a file on disk, so its body cannot be read and followed for changes.',
                $label,
                $file,
            ), $line);
        }

        // PHPStan reflects the first declaration of a class declared twice in a file, PHP runs
        // the one its conditions pick: the method that runs can come from any class on the way.
        $twice = $this->sources->declaredMoreThanOnce($called);
        if (is_string($twice)) {
            throw new VerificationRejected(sprintf(
                '%s cannot be verified: %s, so whether %s and its ancestors are declared once cannot be checked.',
                $label,
                $twice,
                $called->getDisplayName(),
            ), $line);
        }
        if ($twice !== null) {
            [$twiceClass, $twiceFile] = $twice;
            $relation = SourceFiles::relation($twiceClass, $called);
            $which = match ($twiceClass->getName()) {
                $owner->getName() => $twiceClass->getDisplayName(),
                $called->getName() => sprintf('%s, through which it is called,', $twiceClass->getDisplayName()),
                default => sprintf('%s, %s %s of %s,', $twiceClass->getDisplayName(), in_array($relation[0], ['a', 'i'], true) ? 'an' : 'a', $relation, $called->getDisplayName()),
            };
            throw new VerificationRejected(sprintf(
                '%s cannot be verified: %s is declared more than once in %s, under conditions that only running the file decides, so the body that runs is not known. Call a method of a class declared once.',
                $label,
                $which,
                $twiceFile,
            ), $line);
        }
        $declarations = SourceFiles::declarations($this->sources->parse($file, $line), $owner->getName());
        // By start line too, so that the body translated is the one of the class PHPStan reflects.
        $startLine = $nativeClass->getStartLine();
        $classNode = null;
        foreach ($declarations as $declaration) {
            if ($declaration->getStartLine() === $startLine) {
                $classNode = $declaration;
            }
        }
        $methodNode = $classNode?->getMethod($method->getName());

        if ($methodNode === null) {
            throw new VerificationRejected(sprintf('The body of %s cannot be found; methods that come from a trait are not supported.', $label), $line);
        }
        if ($methodNode->stmts === null) {
            throw new VerificationRejected(sprintf('%s has no body.', $label), $line);
        }
        if (StatementTranslator::isGenerator($methodNode->stmts)) {
            throw new VerificationRejected(sprintf('%s contains a yield, so calling it returns a Generator.', $label), $line);
        }
        foreach ($methodNode->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (strcasecmp($attribute->name->toString(), 'Deprecated') === 0) {
                    throw new VerificationRejected(sprintf(
                        '%s is #[\Deprecated]: calling it triggers E_USER_DEPRECATED, which runs the error handler.',
                        $label,
                    ), $line);
                }
            }
        }

        return $methodNode;
    }

    /**
     * `Enum::cases()` is provided by PHP: a list of the cases, written out, is what it returns.
     */
    private static function casesRefusal(ClassReflection $enum): string
    {
        $short = $enum->getNativeReflection()->getShortName();
        $names = array_keys($enum->getEnumCases());
        $example = implode(', ', array_map(static fn (string $case): string => $short . '::' . $case, array_slice($names, 0, 2)));
        if (count($names) > 2) {
            $example .= ', ...';
        }

        return sprintf(
            '%s::cases() is built into PHP, so there is no body to translate; write the cases you need as a list%s.',
            $enum->getDisplayName(),
            $names === [] ? '' : sprintf(', such as [%s]', $example),
        );
    }

    /**
     * @return array<string, Sort>
     */
    private function parameterSorts(ExtendedMethodReflection $method, string $label, int $line): array
    {
        $natives = $method->getDeclaringClass()->getNativeReflection()->getMethod($method->getName())->getParameters();
        $sorts = [];
        foreach ($method->getOnlyVariant()->getParameters() as $index => $parameter) {
            $declared = $natives[$index] ?? null;
            if ($declared === null || $declared->isVariadic() || $declared->isPassedByReference()) {
                throw new VerificationRejected(sprintf('%s has a variadic or by-reference parameter, which is not supported.', $label), $line);
            }

            // PHP converts an argument by the native type only: an int stays an int for a
            // parameter typed `float` in PHPDoc alone, or natively `int|float`.
            if (!$declared->hasType()) {
                throw new VerificationRejected(sprintf(
                    'Parameter $%s of %s has no native type, so PHP passes its argument as it is; declare the type in the signature.',
                    $parameter->getName(),
                    $label,
                ), $line);
            }
            $sort = $this->types->mapCalleeParameter($parameter->getType(), $line)->sort;
            try {
                $native = $this->types->map($parameter->getNativeType(), $line)->sort;
            } catch (VerificationRejected) {
                $native = null;
            }
            // PHP never converts an array argument, in either typing mode: the native type
            // `array` (or `?array`) holds exactly what an array shape in PHPDoc describes.
            $nativeType = $parameter->getNativeType();
            $nativeNullable = TypeCombinator::containsNull($nativeType);
            $inner = $sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort;
            if ($native === null && ($inner->isShape() || $inner->isList() || $inner->isMap()) && $nativeNullable === $sort->isNullable() && TypeCombinator::removeNull($nativeType)->isArray()->yes()) {
                $native = $sort;
            }
            // Nor an object: the native type `object` (or `?object`) lets an object shape of PHPDoc through as it is.
            if ($native === null && $inner->record?->objectShape === true && $nativeNullable === $sort->isNullable() && TypeCombinator::removeNull($nativeType)->isObject()->yes() && TypeCombinator::removeNull($nativeType)->getObjectClassNames() === []) {
                $native = $sort;
            }
            if ($native === null || !$native->equals($sort)) {
                throw new VerificationRejected(sprintf(
                    'Parameter $%s of %s has the native type %s, which is what PHP converts its argument to, but the PHPDoc type %s; make them agree.',
                    $parameter->getName(),
                    $label,
                    $parameter->getNativeType()->describe(VerbosityLevel::typeOnly()),
                    $parameter->getType()->describe(VerbosityLevel::typeOnly()),
                ), $line);
            }
            $sorts[$parameter->getName()] = $sort;
        }

        return $sorts;
    }

    /**
     * The arguments, in the caller's context, by parameter name. A missing argument
     * is left out and takes its default value in the callee.
     *
     * @param array<Node> $arguments
     * @param array<string, Sort> $parameters
     * @param array<string, Term> $env
     * @return array<string, Term>
     */
    private function bindArguments(ExpressionTranslator $caller, Expr $call, array $arguments, array $parameters, string $label, int $line, array $env, Term $pc): array
    {
        $names = array_keys($parameters);
        $values = [];

        foreach ($arguments as $position => $argument) {
            if (!$argument instanceof Arg || $argument->unpack || $argument->byRef) {
                throw new VerificationRejected('Argument unpacking and first-class callables are not supported.', $line);
            }

            $name = $argument->name?->toString() ?? $names[$position] ?? null;
            if ($name === null || !isset($parameters[$name]) || isset($values[$name])) {
                throw new VerificationRejected(sprintf('Invalid arguments for %s.', $label), $line);
            }

            $values[$name] = $this->coerce(
                $caller->translate($argument->value, $env, $pc),
                $parameters[$name],
                sprintf('Argument $%s of %s', $name, $label),
                $line,
                $caller,
                $argument->value,
            );
        }

        return $values;
    }

    /**
     * What PHP does to an argument before the callee sees it, in both typing modes:
     * nothing, wrapping into a nullable, or converting an int to a float for a
     * parameter whose native type is `float`, `?float` or a union with a float and no int member
     * such as `float|string`, which parameterSorts() ensures.
     */
    private function coerce(Term $value, Sort $target, string $subject, int $line, ExpressionTranslator $translator, Node $at): Term
    {
        if ($value->sort->equals($target)) {
            return $value;
        }
        $this->encoding->registerSort($target);
        $held = $value->sort->isNullable() && $value->sort->inner !== null ? $value->sort->inner : $value->sort;
        if (($held->isShape() || $held->isEmptyList() || $held->isList() || $held->isMap()) && $translator->canCoerceValue($value, $target)) {
            return $translator->coerce($at, $value, $target);
        }
        if ($target->isNullable() && $value->sort->isNull()) {
            return Smt::none($target);
        }
        $projected = $this->projectObjectShape($value, $target, $subject, $line);
        if ($projected !== null) {
            return $projected;
        }

        $inner = $target->isNullable() && $target->inner !== null ? $target->inner : $target;
        if (TypeMapper::acceptsIntAsFloat($inner) && $value->sort->isInt()) {
            $value = $this->encoding->define('f', Smt::intToFloat($value));
        }
        if ($value->sort->equals($inner)) {
            return $target->isNullable() ? Smt::some($value) : $value;
        }
        if (($inner->isUnion() && $translator->canCoerceValue($value, $target)) || ($value->sort->isList() && $inner->isMap())) {
            return $translator->coerce($at, $value, $target);
        }

        throw new VerificationRejected(sprintf('%s is %s, but the parameter is %s.', $subject, $value->sort->describe(), $target->describe()), $line);
    }

    /**
     * An object shape passed to a parameter that declares an object shape with fewer properties: PHP passes the same
     * object, so the callee reads the same value at each property it declares. The model is the record of those
     * properties, taken from the argument; nothing in a verified body can tell the two apart, since it writes no
     * property and compares no object shape by identity. Null when the parameter is not an object shape.
     */
    private function projectObjectShape(Term $value, Sort $target, string $subject, int $line): ?Term
    {
        $nullable = $target->isNullable() && $target->inner !== null;
        $inner = $nullable ? $target->inner : $target;
        $wanted = $inner->record;
        if ($wanted === null || !$wanted->objectShape) {
            return null;
        }
        if ($value->sort->isNullable()) {
            throw new VerificationRejected(sprintf('%s may be null, and its object shape is not the one the parameter declares: check it with `!== null` first, or declare the parameter with the same object shape.', $subject), $line);
        }
        $given = $value->sort->record;
        if ($given === null || !$given->objectShape) {
            throw new VerificationRejected(sprintf('%s is %s, but the parameter is an object shape: pass a value of that object shape.', $subject, $value->sort->describe()), $line);
        }
        $fields = [];
        foreach ($wanted->fields as $name => $sort) {
            $held = $given->fields[$name] ?? null;
            if ($held === null) {
                throw new VerificationRejected(sprintf('%s is an object shape without the property $%s, which the parameter declares.', $subject, $name), $line);
            }
            if (!$held->equals($sort)) {
                throw new VerificationRejected(sprintf('%s has the property $%s of type %s, but the parameter declares it %s; declare it with the same type.', $subject, $name, $held->describe(), $sort->describe()), $line);
            }
            $fields[] = Smt::field($value, $name);
        }
        $this->encoding->registerSort($target);
        $row = $this->encoding->define('row', Smt::construct($inner, $fields));

        return $nullable ? Smt::some($row) : $row;
    }

    /**
     * @param array<string, Sort> $parameters
     * @param array<string, Term> $values
     * @return array{Term, Term} the value of the call, and the condition under which the method returns
     */
    private function translateBody(
        ClassReflection $owner,
        ExtendedMethodReflection $method,
        ClassMethod $node,
        array $parameters,
        array $values,
        ?Term $receiver,
        ?string $statelessThis,
        string $label,
        int $line,
        Term $pc,
        ?ThrowPolicy $policy,
    ): array {
        $resultSort = $this->types->map($method->getOnlyVariant()->getReturnType(), $line)->sort;

        $signature = array_values($parameters);
        $signature[] = $resultSort;
        $namespace = ($position = strrpos($owner->getName(), '\\')) === false ? null : substr($owner->getName(), 0, $position);
        $classes = new ClassNameResolver($this->lookups, $namespace, ClassNameResolver::classesOf($signature), $owner);

        $statelessThis = $method->isStatic() ? null : $statelessThis;
        $thisRefusal = match (true) {
            $method->isStatic() => 'There is no $this in a static method.',
            $statelessThis !== null => MethodEncoder::statelessRefusal($statelessThis),
            default => 'Object state ($this) is not available here.',
        };
        // The calls that lead here from the verified method, outermost first, this one last.
        $calls = array_slice($this->stack, 1);
        $body = new ExpressionTranslator($this->encoding, $this->types, $this->enums, $classes, $this->lookups, $this->loaded, false, $line, $thisRefusal, $this, $calls, $policy, statelessThis: $statelessThis);

        $entry = [];
        if ($receiver !== null && !$method->isStatic()) {
            $entry['this'] = $receiver;
        }
        foreach ($node->params as $index => $param) {
            $name = array_keys($parameters)[$index];
            if (isset($values[$name])) {
                $entry[$name] = $this->encoding->define($name, $values[$name]);
                continue;
            }
            if ($param->default === null) {
                throw new VerificationRejected(sprintf('Every parameter of %s without a default value needs an argument.', $label), $line);
            }
            $entry[$name] = $this->coerce($body->translate($param->default, [], $pc), $parameters[$name], sprintf('The default value of $%s', $name), $line, $body, $param->default);
        }

        // The callee was proven assuming its preconditions; here they are checked.
        $loopBounds = LoopBounds::of($this->contracts->read($node)->requires, $body, $this->loopUnroll, $this->maxLoopUnroll);
        $view = $entry;
        foreach ($this->contracts->read($node)->requires as $clause) {
            $contract = (new ExpressionTranslator($this->encoding, $this->types, $this->enums, $classes, $this->lookups, $this->loaded, true, $line, $thisRefusal, $this, $calls, null, $statelessThis))->withLoopBounds($loopBounds);
            $this->encoding->require(new Obligation(
                ObligationKind::RequiresViolated,
                $line,
                $clause->source,
                $pc,
                $contract->translateBoolean($clause->expression, $view, $pc),
                $calls,
            ));
            $view = $contract->narrow($clause->expression, true, $view);
        }

        $returns = new InlinedReturns();
        $statements = new StatementTranslator($body, $this->encoding, $resultSort, $loopBounds, $entry, $calls, $returns);
        $final = $statements->executeMethod($node->stmts ?? [], (new State($entry, $pc))->withView($view));

        if (!$final->reached->isFalse()) {
            $this->encoding->addObligation(new Obligation(ObligationKind::MissingReturn, $line, '', $final->reached, Smt::bool(false), $calls));
        }
        if ($returns->isEmpty() && $pc->isFalse()) {
            // `true || self::check($x)`: PHP never makes this call, so nothing returns and nothing reads its value.
            return [$this->encoding->fresh('call', $resultSort), Smt::bool(false)];
        }
        if ($returns->isEmpty()) {
            throw new VerificationRejected(sprintf('%s never returns.', $label), $line);
        }

        return [$this->encoding->define('call', $returns->value($resultSort)), $returns->any()];
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use LogicException;
use PhpstanContracts\Exception\VerificationRejected;
use PhpstanContracts\Smt\EnumSort;
use PhpstanContracts\Smt\ShapeSort;
use PhpstanContracts\Smt\RecordSort;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PhpstanContracts\Smt\Term;
use PhpstanContracts\Smt\UnionMember;
use PhpstanContracts\Smt\UnionSort;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\MixedType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * Whitelist translation of PHP expressions to SMT terms. Anything not handled
 * here is rejected, which is what keeps verified methods pure.
 *
 * Every method receives the path condition under which the expression is
 * evaluated, so short-circuit operators, ternaries and match arms only incur
 * the safety obligations that are actually reachable.
 *
 * The environment maps a variable name to its current term. It also carries
 * narrowed views: after `$x !== null` the entry for `x` is the unwrapped value,
 * and `dto->field` entries hold a field that a null check has narrowed.
 */
final class ExpressionTranslator
{
    /** 2^53: every int from its opposite to it is a float without loss. */
    private const EXACT_FLOAT_INT = 9007199254740992;

    private const UNION_REFUSAL = 'a union is otherwise supported as a parameter, a return value or a property, with === and match, and in operations that every one of its members supports.';
    private const STRING_TO_NUMBER = 'PHP\'s conversion of numeric strings (leading and trailing whitespace, exponents, \'12abc\' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int|float parameter, such as normalizeRate(int|float $rate).';

    /** @var array<string, 'int'|'float'|'string'|'bool'> */
    private const TYPE_PREDICATES = ['is_int' => 'int', 'is_float' => 'float', 'is_string' => 'string', 'is_bool' => 'bool'];

    private const IN_ARRAY_HAYSTACK = 'in_array() is only supported on a list<T>, or on a list literal such as [self::A, self::B] or a class constant holding one.';

    private const FLOAT_ORDER = [
        '<' => 'fp.lt',
        '<=' => 'fp.leq',
        '>' => 'fp.gt',
        '>=' => 'fp.geq',
    ];

    private readonly Standard $printer;

    /**
     * Whether the expression about to be translated is in tail position: its value is
     * the value of the whole statement, so a `throw` there ends the path and nothing
     * else is computed with the missing value.
     */
    private bool $tail = false;

    /**
     * Whether this translates the receiver or an argument of a call in a contract. The called method takes PHP values,
     * so there, unlike in the rest of the contract, integer arithmetic is PHP's and must not leave the int range.
     */
    private bool $inCall = false;

    /**
     * @param bool $isContract contract expressions use unbounded integer semantics, so overflow is not checked, but for what they pass to a call
     * @param int|null $fixedLine line reported for contract expressions, whose own line numbers are meaningless
     * @param list<string> $calls in an inlined method, the calls that lead to it from the verified method
     * @param string|null $statelessThis the class whose `$this` is a value without state: it can only be the receiver of a call
     */
    public function __construct(
        private readonly Encoding $encoding,
        private readonly TypeMapper $types,
        private readonly EnumRegistry $enums,
        private readonly ClassNameResolver $classes,
        private readonly Lookups $lookups,
        private readonly LoadedFiles $loaded,
        private readonly bool $isContract,
        private readonly ?int $fixedLine = null,
        private readonly string $thisRefusal = 'Object state ($this) is not part of the verified subset yet.',
        private readonly ?MethodInliner $inliner = null,
        private readonly array $calls = [],
        private readonly ?ThrowPolicy $throws = null,
        private readonly ?string $statelessThis = null,
    ) {
        $this->printer = new Standard();
    }

    /** @var list<Term> see {@see self::recordUnfinished()} */
    private array $unfinished = [];

    /**
     * The paths on which an inlined call does not return. There are some only when a loop of the called method is
     * translated as one arbitrary iteration: a path that ends that iteration goes nowhere, because what follows it in
     * PHP is another iteration, which the same translation stands for.
     */
    public function recordUnfinished(Term $path): void
    {
        if ($this->isContract) {
            // Only the encoding for lists of any length gets here, and it is given up: the unrolled one has the answer.
            throw new VerificationRejected('A contract that calls a method with a loop is only proven by unrolling the loop.', $this->fixedLine ?? 0);
        }
        $this->unfinished[] = $path;
    }

    /**
     * The paths recorded since the last call, which the statement that made the calls must not go on with.
     *
     * @return list<Term>
     */
    public function takeUnfinished(): array
    {
        $paths = $this->unfinished;
        $this->unfinished = [];

        return $paths;
    }

    /** The bounds of the lists of the method whose contracts this translates, which all() and count_if() expand to. */
    private ?LoopBounds $loopBounds = null;

    /** @var list<int> the bounds of the all() and count_if() being expanded, outermost first */
    private array $keyBounds = [];

    public function withLoopBounds(LoopBounds $loopBounds): self
    {
        $this->loopBounds = $loopBounds;

        return $this;
    }

    /**
     * @param array<string, Term> $env
     */
    public function translate(Expr $expr, array $env, Term $pc): Term
    {
        $tail = $this->tail;
        $this->tail = false;
        if ($pc->isFalse() && $this->encoding->nulls->isSearching()) {
            // `$best === null || $x > $best` with a $best that is only null: no value is needed, and this encoding is thrown away.
            return Smt::never();
        }

        return match (true) {
            $expr instanceof Int_ => Smt::int($expr->value),
            $expr instanceof Float_ => Smt::floatLiteral($this->floatValue($expr)),
            $expr instanceof String_ => Smt::stringLiteral($this->stringValue($expr)),
            $expr instanceof ConstFetch => $this->constant($expr),
            $expr instanceof Variable => $this->variable($expr, $env),
            $expr instanceof UnaryMinus => $this->unaryMinus($expr, $env, $pc),
            $expr instanceof BooleanNot => Smt::not($this->translateBoolean($expr->expr, $env, $pc)),
            $expr instanceof BinaryOp => $this->binary($expr, $env, $pc, $tail),
            $expr instanceof Ternary => $this->ternary($expr, $env, $pc, $tail),
            $expr instanceof Match_ => $this->match($expr, $env, $pc, $tail),
            $expr instanceof Expr\Throw_ => $this->throwExpression($expr, $env, $pc, $tail),
            $expr instanceof FuncCall => $this->functionCall($expr, $env, $pc),
            $expr instanceof ClassConstFetch => $this->classConstant($expr, $env, $pc),
            $expr instanceof StaticCall => $this->staticCall($expr, $env, $pc, $tail),
            $expr instanceof Expr\MethodCall => $this->methodCall($expr, $env, $pc, $tail),
            $expr instanceof PropertyFetch => $this->propertyFetch($expr, $env, $pc),
            $expr instanceof NullsafePropertyFetch => $this->nullsafePropertyFetch($expr, $env, $pc),
            $expr instanceof New_ => $this->construct($expr, $env, $pc),
            $expr instanceof Isset_ => $this->issetExpression($expr, $env, $pc),
            $expr instanceof Cast\Int_ => $this->castToInt($expr, $env, $pc),
            $expr instanceof Cast\Double => $this->castToFloat($expr, $env, $pc),
            $expr instanceof Cast\String_ => $this->toPhpString($expr, $this->translate($expr->expr, $env, $pc), true),
            $expr instanceof Node\Scalar\InterpolatedString => $this->interpolate($expr, $env, $pc),
            $expr instanceof Expr\Array_ => $this->arrayLiteral($expr, $env, $pc),
            $expr instanceof Expr\ArrayDimFetch => $this->arrayDimFetch($expr, $env, $pc),
            $expr instanceof Expr\Instanceof_ => $this->instanceOf($expr, $env, $pc),
            default => throw $this->reject($expr, $this->explainUnsupported($expr)),
        };
    }

    /**
     * Translates the value of a statement: the right side of an assignment, a returned
     * value, or a `throw` statement. A `throw` is allowed there, and in the branches of
     * `match`, `?:` and `??` that form that value.
     *
     * @param array<string, Term> $env
     */
    public function translateTail(Expr $expr, array $env, Term $pc): Term
    {
        return $this->translateBranch($expr, $env, $pc, true);
    }

    /**
     * The paths that reached a `throw` since the last call.
     *
     * @return list<Term>
     */
    public function takeThrows(): array
    {
        return $this->throws?->take() ?? [];
    }

    /**
     * The exceptions this body may throw and the paths that threw, null where a
     * `throw` cannot appear.
     */
    public function throwPolicy(): ?ThrowPolicy
    {
        return $this->throws;
    }

    /**
     * The line a diagnostic about `$node` is reported at: the line of the call when this
     * translates the body of a called method, which can be in another file.
     */
    public function reportedLine(Node $node): int
    {
        return $this->lineOf($node);
    }

    /**
     * @param array<string, Term> $env
     */
    private function translateBranch(Expr $expr, array $env, Term $pc, bool $tail): Term
    {
        $this->tail = $tail;

        return $this->translate($expr, $env, $pc);
    }

    /**
     * @param array<string, Term> $env
     */
    public function translateBoolean(Expr $expr, array $env, Term $pc): Term
    {
        $term = $this->translate($expr, $env, $pc);
        if ($term->sort->isNever() && $pc->isFalse() && $this->encoding->nulls->isSearching()) {
            return Smt::bool(false);
        }
        if ($term->sort->isInt() && !$this->isContract) {
            // An int is true exactly when it is not 0: no other value of the type is false, unlike "0", 0.0, NAN or [].
            // A contract is written for the reader, and must say what it compares.
            return Smt::not(Smt::eq($term, Smt::int(0)));
        }
        if (!$term->sort->isBool()) {
            throw $this->reject(
                $expr,
                sprintf(
                    'Expected a bool expression but got %s (implicit truthiness is not supported).%s',
                    $term->sort->describe(),
                    $term->sort->isArrayLike() ? ' Write count($list) > 0 or count($list) === 0 to test whether a list is empty.' : '',
                ),
            );
        }

        return $term;
    }

    /**
     * Gives a value the sort a variable, return type or field expects, wrapping
     * a plain value into a nullable one and turning `null` into the none value.
     */
    public function coerce(Node $at, Term $term, Sort $target): Term
    {
        if ($term->sort->equals($target)) {
            return $term;
        }
        if ($term->sort->isEmptyList()) {
            $list = $target->isNullable() ? $target->inner : $target;
            if ($list !== null && $list->isList()) {
                $empty = $this->emptyListOf($list);
                $this->encoding->registerSort($target);

                return $target->isNullable() ? Smt::some($empty) : $empty;
            }
            if ($list !== null && $list->isMap()) {
                $empty = $this->emptyMapOf($list);
                $this->encoding->registerSort($target);

                return $target->isNullable() ? Smt::some($empty) : $empty;
            }
        }
        if ($term->sort->isNull() && $target->isNullable()) {
            return $this->none($target);
        }
        if ($target->isNullable() && $target->inner !== null && $term->sort->equals($target->inner)) {
            return $this->some($term);
        }
        $plainTarget = $target->isNullable() && $target->inner !== null ? $target->inner : $target;
        if (
            $plainTarget->isUnion()
            && $target->isNullable()
            && $term->sort->isNullable()
            && $term->sort->inner !== null
            && $this->canCoerce($term->sort->inner, $plainTarget)
        ) {
            $nullable = $this->encoding->define('c', $term);

            return Smt::ite(
                Smt::isNone($nullable),
                $this->none($target),
                $this->some($this->intoUnion(Smt::unwrap($nullable), $plainTarget)),
            );
        }
        if ($plainTarget->isUnion() && $this->canCoerceValue($term, $target)) {
            $value = $this->intoUnion($term, $plainTarget);

            return $target->isNullable() ? $this->some($value) : $value;
        }
        $source = $term->sort->isNullable() && $term->sort->inner !== null ? $term->sort->inner : $term->sort;
        if (($source->isList() || $source->isMap()) && $this->canWiden($source, $plainTarget) && ($target->isNullable() || !$term->sort->isNullable())) {
            return $this->widenContainer($term, $target);
        }
        if ($term->sort->isShape() && $this->canCoerce($term->sort, $target)) {
            $inner = $target->isNullable() ? $target->inner : $target;
            if ($inner !== null) {
                $rebuilt = $this->rebuildShape($at, $term, $inner);

                return $target->isNullable() ? Smt::some($rebuilt) : $rebuilt;
            }
        }
        if ($term->sort->isShape() && $this->canConvertToMap($term, $plainTarget)) {
            $map = $this->closedToMap($at, $term, $plainTarget->element);

            return $target->isNullable() ? $this->some($map) : $map;
        }

        $hint = $this->listForMapHint($source, $plainTarget);
        if ($hint !== '') {
            throw $this->reject($at, sprintf('Cannot use a %s where an %s is expected.%s', $term->sort->describe(), $target->describe(), $hint));
        }

        throw $this->reject($at, sprintf('Cannot use a %s where a %s is expected.', $term->sort->describe(), $target->describe()));
    }

    /**
     * What a condition tells about nullable variables and fields on the path where it is `$truth`.
     *
     * @param array<string, Term> $env
     * @return array<string, Term>
     */
    public function narrow(Expr $condition, bool $truth, array $env): array
    {
        if ($condition instanceof BooleanNot) {
            return $this->narrow($condition->expr, !$truth, $env);
        }

        if ($condition instanceof BinaryOp\BooleanAnd || $condition instanceof BinaryOp\LogicalAnd) {
            return $truth
                ? $this->narrow($condition->right, true, $this->narrow($condition->left, true, $env))
                : $env;
        }

        if ($condition instanceof BinaryOp\BooleanOr || $condition instanceof BinaryOp\LogicalOr) {
            return $truth
                ? $env
                : $this->narrow($condition->right, false, $this->narrow($condition->left, false, $env));
        }

        if ($condition instanceof BinaryOp\Identical || $condition instanceof BinaryOp\NotIdentical) {
            $subject = $this->subjectComparedToNull($condition);
            $nonNull = ($condition instanceof BinaryOp\NotIdentical) === $truth;
            if ($subject !== null) {
                return $nonNull ? $this->markNonNull($subject, $env) : $env;
            }

            $compared = $this->subjectComparedToBool($condition);

            return $compared === null ? $env : $this->narrowMembers($compared[0], $compared[1] ? 'true' : 'false', !$nonNull, $env);
        }

        // Only the names that narrow are looked up, as each lookup is recorded for the result cache.
        $function = null;
        if ($condition instanceof FuncCall && $condition->name instanceof Name) {
            $global = GlobalNames::globalName($condition->name, $this->classes->namespace());
            if ($global !== null && (strtolower($global) === 'is_null' || isset(self::TYPE_PREDICATES[strtolower($global)]))) {
                $function = GlobalNames::globalFunction($this->lookups, $this->classes->namespace(), $condition->name);
            }
        }

        if ($condition instanceof FuncCall && $function === 'is_null') {
            $argument = $condition->args[0] ?? null;

            return $argument instanceof Arg && !$truth ? $this->markNonNull($argument->value, $env) : $env;
        }

        if ($condition instanceof FuncCall && $function !== null) {
            $argument = $condition->args[0] ?? null;
            if (isset(self::TYPE_PREDICATES[$function]) && $argument instanceof Arg && count($condition->args) === 1) {
                return $this->narrowMembers($argument->value, self::TYPE_PREDICATES[$function], $truth, $env);
            }
        }

        if ($condition instanceof Isset_ && $truth) {
            foreach ($condition->vars as $variable) {
                $env = $this->markNonNull($variable, $env);
            }
        }

        if ($condition instanceof Expr\Instanceof_) {
            return $this->narrowInstance($condition, $truth, $env);
        }

        return $env;
    }

    /**
     * `$x instanceof C` keeps the members of the union that are a C when it holds, and the others when it does not.
     * A check that the translation rejects narrows nothing: the translation reports it.
     *
     * @param array<string, Term> $env
     * @return array<string, Term>
     */
    private function narrowInstance(Expr\Instanceof_ $condition, bool $truth, array $env): array
    {
        $path = $this->pathOf($condition->expr);
        $current = $path === null ? null : $this->viewOf($condition->expr, $path, $env);
        if ($current === null) {
            return $env;
        }
        try {
            $decisions = $this->instanceDecisions($condition, $current->sort);
        } catch (VerificationRejected) {
            return $env;
        }

        return $this->narrowMembers($condition->expr, 'instance', $truth, $env, $decisions);
    }

    /**
     * @param array<string, Term> $env
     */
    private function instanceOf(Expr\Instanceof_ $expr, array $env, Term $pc): Term
    {
        $subject = $this->translate($expr->expr, $env, $pc);
        $decisions = $this->instanceDecisions($expr, $subject->sort);
        $nullable = $subject->sort->isNullable() && $subject->sort->inner !== null;
        $plain = $nullable ? $subject->sort->inner : $subject->sort;
        if (!$plain->isUnion()) {
            // A data class or enum, which is a C (the check is rejected otherwise): true when it holds a value.
            return $nullable ? Smt::not(Smt::isNone($subject)) : Smt::bool(true);
        }

        $value = $nullable ? Smt::unwrap($subject) : $subject;
        $testers = [];
        foreach ($decisions as $position => $isInstance) {
            if ($isInstance) {
                $testers[] = Smt::unionIs($value, $position);
            }
        }
        $any = Smt::any(...$testers);

        return $nullable ? Smt::all(Smt::not(Smt::isNone($subject)), $any) : $any;
    }

    /**
     * For each member of a union, or the only member of a nullable data class or enum, whether every value of
     * that member is a C. A member that is not a class (an int, a string) never is. The check is rejected when
     * a subclass of a member could be a C without the member being one, and when no member can be a C: the check
     * would be always false. A data class that is a C is accepted (it is what a union is narrowed to), and is true.
     *
     * @return array<int, bool> by position in the union (position 0 for the only member of a nullable)
     */
    private function instanceDecisions(Expr\Instanceof_ $expr, Sort $sort): array
    {
        if (!$expr->class instanceof Name) {
            throw $this->reject($expr, '$x instanceof with a class that is not written as a name is not supported: write the class name.');
        }
        $original = $expr->class->getAttribute('originalName');
        $written = $original instanceof Name ? $original->toString() : $expr->class->toString();
        $className = $this->classes->resolve($expr->class, $this->lineOf($expr));
        if (!$this->lookups->hasClass($className)) {
            throw $this->reject($expr, sprintf('Cannot resolve class %s; write its fully qualified name.', $written));
        }
        $target = $this->lookups->getClass($className);

        $nullable = $sort->isNullable() && $sort->inner !== null;
        $plain = $nullable ? $sort->inner : $sort;
        $path = $this->pathOf($expr->expr);
        $subject = $path === null ? $this->printer->prettyPrintExpr($expr->expr) : '$' . $path;
        $members = $plain->isUnion() ? array_map(static fn (UnionMember $member): Sort => $member->sort, $plain->union->members ?? []) : [$plain];
        $literals = $plain->isUnion() ? array_map(static fn (UnionMember $member): bool => $member->literal !== null, $plain->union->members ?? []) : [false];
        $decisions = [];
        foreach ($members as $position => $member) {
            if ($member->record?->objectShape === true) {
                throw $this->reject($expr, sprintf('%s instanceof %s is not supported: an object shape can be an object of any class.', $subject, $written));
            }
            $memberClass = $literals[$position] ? null : self::classNameOf($member);
            if ($memberClass === null || !$this->lookups->hasClass($memberClass)) {
                $decisions[$position] = false;
                continue;
            }
            $class = $this->lookups->getClass($memberClass);
            $decision = InstanceCheck::decide(
                $class->is($target->getName()),
                $class->isEnum() || $class->isFinalByKeyword(),
                InstanceCheck::isImplementable($target->getName(), $target->isInterface()),
                $target->is($class->getName()),
            );
            if ($member->record?->opaque !== null && $decision !== InstanceCheck::Always) {
                // The declared type of a date can be an interface that a class of either kind implements.
                throw $this->reject($expr, sprintf('%s instanceof %s depends on the class of the date, which is not modelled: %s', $subject, $written, $member->record->opaque));
            }
            if ($decision === InstanceCheck::Undecided) {
                $short = substr($class->getName(), (int) strrpos('\\' . $class->getName(), '\\'));

                throw $this->reject($expr, sprintf(
                    '%s instanceof %s cannot be decided from the type %s: %s is not final, so a subclass of %s could also be an instance of %s. Make %s final, or compare with a member of the union.',
                    $subject,
                    $written,
                    $sort->describe(),
                    $short,
                    $short,
                    $written,
                    $short,
                ));
            }
            $decisions[$position] = $decision === InstanceCheck::Always;
        }

        if (!in_array(true, $decisions, true)) {
            throw $this->reject($expr, sprintf(
                '%s is not a member of the type %s, so %s instanceof %s is always false; remove the check.',
                $written,
                $sort->describe(),
                $subject,
                $written,
            ));
        }

        return $decisions;
    }

    private static function classNameOf(Sort $sort): ?string
    {
        return $sort->record->className ?? $sort->enum->className ?? null;
    }

    public function reject(Node $at, string $message): VerificationRejected
    {
        return new VerificationRejected($message, $this->lineOf($at));
    }

    private function lineOf(Node $node): int
    {
        return $this->fixedLine ?? $node->getStartLine();
    }

    private function constant(ConstFetch $expr): Term
    {
        $namespace = $this->classes->namespace();

        // true, false and null are the only case-insensitive constants, and no namespace can shadow them.
        $keyword = GlobalNames::keyword($expr->name, $namespace);
        if ($keyword !== null) {
            return match ($keyword) {
                'true' => Smt::bool(true),
                'false' => Smt::bool(false),
                default => Smt::nullLiteral(),
            };
        }

        $global = GlobalNames::globalName($expr->name, $namespace);
        $resolved = GlobalNames::resolvedName($expr->name, $namespace);
        if ($global !== null && !GlobalNames::isGlobalConstant($this->lookups, $namespace, $expr->name)) {
            $candidate = GlobalNames::shadowCandidate($expr->name, $namespace) ?? $resolved;
            if (self::isReadable($global)) {
                throw $this->reject($expr, sprintf(
                    'Constant %s is not part of the verified subset: PHP reads it instead of the built-in constant. Write \%s to read the built-in constant.',
                    $candidate,
                    $global,
                ));
            }
            // PHP reads a constant of the namespace that has no built-in counterpart a body could read.
            throw $this->userConstant($expr, $candidate) ?? $this->unsupportedConstant($expr, $candidate);
        }

        if ($global !== null && PlatformConstants::isModelled($global)) {
            // The value of the platform being proven: the encoding is kept for that platform only.
            return Smt::stringLiteral($this->lookups->platformConstant($global));
        }

        $literal = $global === null ? null : self::bodyConstant($global);
        if ($literal !== null) {
            return $literal;
        }

        $family = $global === null ? null : PlatformConstants::family($global);
        if ($global !== null && $family !== null) {
            $instruction = $family === 'os'
                ? "Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."
                : 'Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.';

            throw $this->reject($expr, sprintf('Constant %s is not part of the verified subset: it %s %s', $global, PlatformConstants::reason($family), $instruction));
        }

        if ($global !== null && self::isFixed($global)) {
            $short = self::shortName($global);

            throw $this->reject($expr, sprintf(
                'Constant %s can be read in a verified method or a contract only through a class constant. Declare private const %s = %s; and read self::%s.',
                $global,
                $short,
                $global,
                $short,
            ));
        }

        $user = $this->userConstant($expr, $resolved);
        if ($user !== null) {
            throw $user;
        }

        $last = GlobalNames::builtinLast($expr->name, $namespace);
        if ($last !== null) {
            throw $this->reject($expr, sprintf(
                'Constant %s is not part of the verified subset: it is not the built-in constant %s. PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. %s',
                $resolved,
                $last,
                self::builtinAdvice($last),
            ));
        }

        throw $this->unsupportedConstant($expr, $resolved);
    }

    /**
     * The refusal of a constant that PHP finds and that is not built into PHP or an extension, or null when
     * there is none.
     */
    private function userConstant(ConstFetch $expr, string $name): ?VerificationRejected
    {
        $fq = new Name\FullyQualified($name);
        if (!$this->lookups->hasConstant($fq, null) || $this->lookups->getConstant($fq, null)->isBuiltin()->yes()) {
            return null;
        }

        return $this->reject($expr, sprintf(
            'Constant %s is not part of the verified subset: it is a global constant, and PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.',
            $name,
        ));
    }

    /**
     * The refusal of a constant that a verified method does not read: an unknown name, or a constant of
     * PHP or an extension outside the subset.
     */
    private function unsupportedConstant(ConstFetch $expr, string $name): VerificationRejected
    {
        if (!$this->lookups->hasConstant(new Name\FullyQualified($name), null)) {
            return $this->reject($expr, sprintf(
                'Constant %s is not part of the verified subset: no constant of that name is known. Fix the name: constant names are case-sensitive, except true, false and null.',
                $name,
            ));
        }

        return $this->reject($expr, sprintf(
            'Constant %s is not part of the verified subset (supported in a verified method and its contracts: true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, NAN, INF, and PHP_EOL, DIRECTORY_SEPARATOR, PATH_SEPARATOR, PHP_OS_FAMILY and PHP_SHLIB_SUFFIX, which are proven for each system of contracts.platforms; PHP_INT_SIZE, PHP_FLOAT_DIG and the M_* math constants through a class constant). Its value can differ between PHP versions, systems or installations. Read it where the code runs and pass it in as a parameter, or compare with the constant outside the verified method.',
            $name,
        ));
    }

    /**
     * Whether a verified method and its contracts read the global constant of that name directly: a fixed
     * built-in constant of the body's set, or one modelled per platform.
     */
    private static function isReadable(string $global): bool
    {
        return self::bodyConstant($global) !== null || PlatformConstants::isModelled($global);
    }

    /**
     * Whether the name is a built-in constant whose value is fixed under the 64-bit IEEE target but that a
     * verified method reads only through a class constant (PHP_INT_SIZE, PHP_FLOAT_DIG, the M_* names).
     * The list is the initializer's, so the two cannot drift apart.
     */
    private static function isFixed(string $global): bool
    {
        return self::bodyConstant($global) === null
            && (array_key_exists($global, InitializerInterpreter::BUILTIN_CONSTANTS) || array_key_exists($global, InitializerInterpreter::MATH_CONSTANTS));
    }

    /**
     * The value of a built-in constant that a verified method and its contracts read directly.
     */
    private static function bodyConstant(string $name): ?Term
    {
        return match ($name) {
            'PHP_INT_MAX' => Smt::int(PHP_INT_MAX),
            'PHP_INT_MIN' => Smt::int(PHP_INT_MIN),
            'NAN' => Smt::floatLiteral(NAN),
            'INF' => Smt::floatLiteral(INF),
            'PHP_FLOAT_EPSILON' => Smt::floatLiteral(PHP_FLOAT_EPSILON),
            'PHP_FLOAT_MAX' => Smt::floatLiteral(PHP_FLOAT_MAX),
            'PHP_FLOAT_MIN' => Smt::floatLiteral(PHP_FLOAT_MIN),
            default => null,
        };
    }

    /**
     * What to write instead of a name that only looks like the built-in constant (or keyword) $last.
     */
    private static function builtinAdvice(string $last): string
    {
        // PHP reads the unqualified keyword as the value in every namespace, so it needs no backslash.
        if (in_array($last, ['true', 'false', 'null'], true)) {
            return sprintf('Write %s to read the built-in constant.', $last);
        }
        if (self::isReadable($last)) {
            return sprintf('Write \%s to read the built-in constant.', $last);
        }
        $family = PlatformConstants::family($last);
        if ($family !== null) {
            $instruction = $family === 'os'
                ? "Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover."
                : 'Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.';

            return sprintf('Writing \%s would read the built-in constant, which is refused too: it %s %s', $last, PlatformConstants::reason($family), $instruction);
        }
        // A fixed constant that a verified method reads through a class constant.
        $short = self::shortName($last);

        return sprintf(
            'Writing \%s would read the built-in constant, which is refused too: it can be read in a verified method or a contract only through a class constant. Declare private const %s = %s; and read self::%s.',
            $last,
            $short,
            $last,
            $short,
        );
    }

    /**
     * The name of the class constant to declare for a built-in constant: without its leading M_ or PHP_,
     * unless what remains starts with a digit, which a constant name cannot (M_1_PI keeps its name).
     */
    private static function shortName(string $name): string
    {
        foreach (['M_', 'PHP_'] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                $rest = substr($name, strlen($prefix));

                return preg_match('/^[A-Za-z]/', $rest) === 1 ? $rest : $name;
            }
        }

        return $name;
    }

    /**
     * @param array<string, Term> $env
     */
    private function variable(Variable $expr, array $env): Term
    {
        if (!is_string($expr->name)) {
            throw $this->reject($expr, 'Variable variables ($$name) are forbidden in verified methods.');
        }
        if ($expr->name === 'this') {
            // Present only in a method of an enum or a readonly data class, see MethodEncoder.
            // A stateless class has no `$this` term: it is only the receiver of a call, see methodCall().
            return $env['this'] ?? throw $this->reject($expr, $this->thisRefusal);
        }

        return $env[$expr->name]
            ?? throw $this->reject($expr, sprintf('Variable $%s is not defined at this point.', $expr->name));
    }

    /**
     * @param array<string, Term> $env
     */
    private function unaryMinus(UnaryMinus $expr, array $env, Term $pc): Term
    {
        return $this->negation($expr, $this->translate($expr->expr, $env, $pc), $pc);
    }

    private function negation(UnaryMinus $expr, Term $operand, Term $pc): Term
    {
        return match (true) {
            $operand->sort->isInt() => $this->checked(Smt::negate($operand), $expr, $pc),
            $operand->sort->isFloat() => Smt::fpUnary('fp.neg', $operand),
            $this->unionHolds($operand, ['int', 'float']) => $this->lift([$operand], $pc, fn (array $members, Term $memberPc): Term => $this->negation($expr, $members[0], $memberPc)),
            $operand->sort->isString() => throw $this->reject($expr->expr, $this->stringToNumber('A string operand of unary "-"')),
            default => throw $this->reject($expr->expr, $this->expected('a number', $operand, $expr->expr, ['int', 'float'])),
        };
    }


    /**
     * @param array<string, Term> $env
     */
    private function binary(BinaryOp $expr, array $env, Term $pc, bool $tail): Term
    {
        if ($expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd) {
            $left = $this->translateBoolean($expr->left, $env, $pc);
            $right = $this->translateBoolean(
                $expr->right,
                $this->narrow($expr->left, true, $env),
                Smt::all($pc, $left),
            );

            return Smt::all($left, $right);
        }

        if ($expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr) {
            $left = $this->translateBoolean($expr->left, $env, $pc);
            $right = $this->translateBoolean(
                $expr->right,
                $this->narrow($expr->left, false, $env),
                Smt::all($pc, Smt::not($left)),
            );

            return Smt::any($left, $right);
        }

        if ($expr instanceof BinaryOp\Coalesce) {
            return $this->coalesce($expr, $env, $pc, $tail);
        }

        $left = $this->translate($expr->left, $env, $pc);
        $right = $this->translate($expr->right, $env, $pc);

        return match (true) {
            $expr instanceof BinaryOp\Plus => $this->arithmetic('+', 'add', $expr, $left, $right, $pc),
            $expr instanceof BinaryOp\Minus => $this->arithmetic('-', 'sub', $expr, $left, $right, $pc),
            $expr instanceof BinaryOp\Mul => $this->arithmetic('*', 'mul', $expr, $left, $right, $pc),
            $expr instanceof BinaryOp\Div => $this->division($expr, $left, $right, $pc),
            $expr instanceof BinaryOp\Mod => $this->modulo($expr, $left, $right, $pc),
            $expr instanceof BinaryOp\Smaller => $this->comparison('<', $expr, $left, $right),
            $expr instanceof BinaryOp\SmallerOrEqual => $this->comparison('<=', $expr, $left, $right),
            $expr instanceof BinaryOp\Greater => $this->comparison('>', $expr, $left, $right),
            $expr instanceof BinaryOp\GreaterOrEqual => $this->comparison('>=', $expr, $left, $right),
            $expr instanceof BinaryOp\Identical => $this->strictOperands($expr, $left, $right),
            $expr instanceof BinaryOp\NotIdentical => Smt::not($this->strictOperands($expr, $left, $right)),
            $expr instanceof BinaryOp\Equal => $this->looseEquals($expr, $left, $right),
            $expr instanceof BinaryOp\NotEqual => Smt::not($this->looseEquals($expr, $left, $right)),
            $expr instanceof BinaryOp\Concat => $this->concat($expr, $left, $right),
            default => throw $this->reject($expr, sprintf('Operator "%s" is not part of the verified subset.', $expr->getOperatorSigil())),
        };
    }

    /**
     * @param '+'|'-'|'*' $integerOperator
     * @param 'add'|'sub'|'mul' $floatOperation
     */
    private function arithmetic(string $integerOperator, string $floatOperation, BinaryOp $expr, Term $left, Term $right, Term $pc): Term
    {
        $this->requireNumber($expr->left, $left, sprintf('A string operand of "%s"', $expr->getOperatorSigil()));
        $this->requireNumber($expr->right, $right, sprintf('A string operand of "%s"', $expr->getOperatorSigil()));

        if ($left->sort->isUnion() || $right->sort->isUnion()) {
            return $this->lift([$left, $right], $pc, fn (array $members, Term $memberPc): Term => $this->arithmetic($integerOperator, $floatOperation, $expr, $members[0], $members[1], $memberPc));
        }

        if ($left->sort->isInt() && $right->sort->isInt()) {
            if ($integerOperator === '*' && !$this->isConstant($left) && !$this->isConstant($right)) {
                $this->encoding->noteNonLinear('product', $this->printer->prettyPrintExpr($expr));
            }
            return $this->checked(Smt::arithmetic($integerOperator, $left, $right), $expr, $pc);
        }


        [$left, $right] = $this->promote($left, $right);

        return $this->encoding->define('f', Smt::fpArithmetic($floatOperation, $left, $right));
    }

    private function division(BinaryOp $expr, Term $left, Term $right, Term $pc): Term
    {
        $this->requireNumber($expr->left, $left, 'A string operand of "/"');
        $this->requireNumber($expr->right, $right, 'A string operand of "/"');

        if ($left->sort->isUnion() || $right->sort->isUnion()) {
            return $this->lift([$left, $right], $pc, fn (array $members, Term $memberPc): Term => $this->division($expr, $members[0], $members[1], $memberPc));
        }

        if ($left->sort->isInt() && $right->sort->isInt()) {
            throw $this->reject($expr, 'The "/" operator on two ints yields an int when the division is exact and a float otherwise, which is not modelled: use intdiv() for a whole quotient, cast it at once, as in (int) ceil($a / $b) or (int) floor($a / $b), to round it, or convert one operand, as in (float) $a / $b, for a ratio.');
        }


        [$left, $right] = $this->promote($left, $right);
        $this->obligate(ObligationKind::DivisionByZero, $expr, $pc, Smt::not(Smt::fpIs('fp.isZero', $right)));

        return $this->encoding->define('f', Smt::fpArithmetic('div', $left, $right));
    }

    private function moduloMessage(Term $operand, Node $at): string
    {
        $message = 'The "%" operator converts its operands to int; use it on ints.';
        return $this->holdsUnion($operand->sort) ? $message . ' Here ' . $this->unionRefusal($operand->sort, $at, ['int']) : $message;
    }

    private function modulo(BinaryOp $expr, Term $left, Term $right, Term $pc): Term
    {
        $this->requireInt($expr->left, $left, $this->moduloMessage($left, $expr->left));
        $this->requireInt($expr->right, $right, $this->moduloMessage($right, $expr->right));
        $this->requireNonZero($expr, $right, $pc);
        if (!$this->isConstant($right)) {
            $this->encoding->noteNonLinear('modulo', $this->printer->prettyPrintExpr($expr));
        }

        return $this->encoding->define('mod', Smt::call('php_mod', Sort::int(), $left, $right));
    }

    /**
     * @param '<'|'<='|'>'|'>=' $operator
     */
    private function comparison(string $operator, BinaryOp $expr, Term $left, Term $right): Term
    {
        if ($left->sort->isArrayLike() || $right->sort->isArrayLike()) {
            throw $this->reject($expr, sprintf('Arrays cannot be ordered with %s: PHP compares them by count, then key by key, which is not modelled. Compare count($list) or the elements.', $operator));
        }
        if ($left->sort->isString() && $right->sort->isString()) {
            // Two strings are not a conversion to a number: PHP compares them numerically only when both look like numbers.
            throw $this->reject($expr, sprintf(
                'Strings cannot be ordered with %s: PHP compares two strings as numbers when both look like numbers, and byte by byte otherwise, which is not modelled. Compare ints instead, such as timestamps for dates or the position of a value in a list.',
                $operator,
            ));
        }
        $dates = $this->instants($expr, $left, $right);
        if ($dates !== null) {
            return Smt::compare($operator, ...$dates);
        }
        $this->requireNumber($expr->left, $left, sprintf('A string operand of "%s"', $operator));
        $this->requireNumber($expr->right, $right, sprintf('A string operand of "%s"', $operator));

        if ($left->sort->isUnion() || $right->sort->isUnion()) {
            return $this->lift([$left, $right], Smt::bool(true), fn (array $members): Term => $this->comparison($operator, $expr, $members[0], $members[1]));
        }

        if ($left->sort->isInt() && $right->sort->isInt()) {
            return Smt::compare($operator, $left, $right);
        }


        [$left, $right] = $this->promote($left, $right);

        return Smt::fpCompare(self::FLOAT_ORDER[$operator], $left, $right);
    }

    /**
     * The instants of two dates, which PHP compares whatever their classes and time zones, or null when neither is a date.
     *
     * @return array{Term, Term}|null
     */
    private function instants(Expr $expr, Term $left, Term $right): ?array
    {
        $refusal = null;
        $instants = [];
        foreach ([$left, $right] as $operand) {
            $opaque = ($operand->sort->isNullable() && $operand->sort->inner !== null ? $operand->sort->inner : $operand->sort)->record?->opaque;
            $refusal ??= $opaque;
            if ($opaque !== null && !$operand->sort->isNullable()) {
                $this->encoding->noteFieldRead($operand->sort->smt, RecordSort::INSTANT);
                $instants[] = Smt::field($operand, RecordSort::INSTANT);
            }
        }
        if ($refusal === null) {
            return null;
        }
        if (count($instants) !== 2) {
            throw $this->reject($expr, $left->sort->isNullable() || $right->sort->isNullable() || $left->sort->isNull() || $right->sort->isNull()
                ? 'A date that may be null cannot be compared with another one: PHP converts null and the date to bools. Check it first with `!== null`.'
                : sprintf('A date is only compared with another date, not %s with %s: %s', $left->sort->describe(), $right->sort->describe(), $refusal));
        }

        return [$instants[0], $instants[1]];
    }

    private function strictOperands(BinaryOp $expr, Term $left, Term $right): Term
    {
        $this->requireStableIntegerType($expr, $expr->left, $left->sort, $expr->right, $right->sort);
        return $this->identical($expr, $left, $right);
    }

    /**
     * In a contract, integer arithmetic is mathematical: its int member can hold a value that PHP
     * turns into a float. A strict comparison that looks at the member type, against a float or a
     * union with a float member, would then answer differently from PHP.
     */
    private function requireStableIntegerType(Expr $at, Expr $leftExpr, Sort $left, ?Expr $rightExpr, Sort $right): void
    {
        if (!$this->isContract || (!$this->holdsUnion($left) && !$this->holdsUnion($right))) {
            return;
        }
        foreach ([[$leftExpr, $left, $right], [$rightExpr, $right, $left]] as [$operand, $sort, $other]) {
            if ($operand !== null && !$this->isPlainOperand($operand) && $this->holdsMember($sort, 'int') && $this->holdsMember($other, 'float')) {
                throw $this->reject($at, sprintf(
                    'Integer arithmetic in a contract is mathematical, so the PHP type of `%s` (an int that overflows becomes a float) is not modelled when it is compared with ===, !== or in_array(strict: true) against a value that may be a float: compare it with ==, or apply the comparison to a variable, to $result or to a property.',
                    $this->printer->prettyPrintExpr($operand),
                ));
            }
        }
    }

    private function holdsUnion(Sort $sort): bool
    {
        return ($sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort)->isUnion();
    }

    private function holdsMember(Sort $sort, string $type): bool
    {
        $plain = $sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort;
        if ($plain->isUnion()) {
            foreach ($plain->union->members ?? [] as $member) {
                if ($member->hasPayload() && ($type === 'int' ? $member->sort->isInt() : $member->sort->isFloat())) {
                    return true;
                }
            }
            return false;
        }
        return $type === 'int' ? $plain->isInt() : $plain->isFloat();
    }

    /**
     * PHP `===`: same type and same value. An int never identical to a float.
     */
    private function identical(Expr $expr, Term $left, Term $right): Term
    {
        if ($left->sort->isNull() || $right->sort->isNull()) {
            $other = $left->sort->isNull() ? $right : $left;

            return match (true) {
                $other->sort->isNull() => Smt::bool(true),
                $other->sort->isNullable() => Smt::isNone($other),
                default => Smt::bool(false),
            };
        }

        if ($left->sort->isArrayLike() || $right->sort->isArrayLike()) {
            return $this->identicalArrays($expr, $left, $right);
        }

        $holdsUnion = static fn (Sort $sort): bool => ($sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort)->isUnion();
        if ($holdsUnion($left->sort) || $holdsUnion($right->sort)) {
            return $this->unionIdentical($expr, $left, $right);
        }

        if ($left->sort->isNullable() && $left->sort->inner !== null && $left->sort->inner->equals($right->sort)) {
            $right = $this->some($right);
        } elseif ($right->sort->isNullable() && $right->sort->inner !== null && $right->sort->inner->equals($left->sort)) {
            $left = $this->some($left);
        }

        if (!$left->sort->equals($right->sort)) {
            throw $this->reject($expr, sprintf(
                '%s === %s is always false in PHP; the operands have different types.',
                $left->sort->describe(),
                $right->sort->describe(),
            ));
        }

        $object = $left->sort->kind === SortKind::Record ? $left->sort : ($left->sort->isNullable() && $left->sort->inner?->kind === SortKind::Record ? $left->sort->inner : null);
        if ($object !== null) {
            throw $this->reject($expr, $object->record->opaque ?? 'Objects are compared by identity with ===; compare their fields instead.');
        }

        return Smt::phpEquals($left, $right);
    }

    /**
     * `===` where an operand is a union: the same member, and payloads that are `===`. A union
     * against a plain value compares with the member of that type; the literal `false` or `true`
     * of a member that holds no payload is compared with the value itself.
     */
    private function unionIdentical(Expr $expr, Term $left, Term $right): Term
    {
        $objects = 'Objects are compared by identity with ===; compare their fields instead.';

        if ($left->sort->isNullable() !== $right->sort->isNullable()) {
            // A value that is not null is never identical to null, so only the other operand's payload is compared.
            $nullableOnTheLeft = $left->sort->isNullable();
            $nullable = $this->encoding->define('c', $nullableOnTheLeft ? $left : $right);
            $payload = Smt::unwrap($nullable);

            return Smt::all(
                Smt::not(Smt::isNone($nullable)),
                $nullableOnTheLeft ? $this->identical($expr, $payload, $right) : $this->identical($expr, $left, $payload),
            );
        }

        if ($left->sort->isNullable() && $right->sort->isNullable()) {
            if (!$left->sort->equals($right->sort)) {
                throw $this->reject($expr, sprintf(
                    '%s === %s is not supported while both operands may be null: check them with `!== null` first.',
                    $left->sort->describe(),
                    $right->sort->describe(),
                ));
            }
            $plain = $left->sort->inner ?? $left->sort;
            foreach ($plain->union->members ?? [] as $member) {
                if ($member->hasPayload() && $member->sort->kind === SortKind::Record) {
                    throw $this->reject($expr, $objects);
                }
            }

            return Smt::phpEquals($left, $right);
        }

        if ($left->sort->isUnion() && $right->sort->isUnion() && $left->sort->union !== null && $right->sort->union !== null) {
            foreach ($left->sort->union->members as $member) {
                if ($member->hasPayload() && $member->sort->kind === SortKind::Record && $right->sort->union->positionOf($member->sort) !== null) {
                    throw $this->reject($expr, $objects);
                }
            }

            return Smt::unionEqualsAcross($left, $right);
        }

        [$union, $other] = $left->sort->isUnion() ? [$left, $right] : [$right, $left];
        $definition = $union->sort->union ?? throw new LogicException('A union operand was expected.');

        if ($other->sort->isBool()) {
            // `false` and `true` members hold no payload: the other operand must be that value. A `bool` member holds the value.
            $cases = [];
            foreach ($definition->members as $position => $member) {
                if (!$member->sort->isBool()) {
                    continue;
                }
                $cases[] = Smt::all(
                    Smt::unionIs($union, $position),
                    $member->literal === null
                        ? Smt::eq(Smt::unionPayload($union, $position), $other)
                        : ($member->literal ? $other : Smt::not($other)),
                );
            }
            if ($cases !== []) {
                return Smt::any(...$cases);
            }
        } else {
            $position = $definition->positionOf($other->sort);
            if ($position !== null) {
                if ($other->sort->kind === SortKind::Record) {
                    throw $this->reject($expr, $objects);
                }

                return Smt::all(Smt::unionIs($union, $position), Smt::phpEquals(Smt::unionPayload($union, $position), $other));
            }
        }

        throw $this->reject($expr, sprintf(
            '%s === %s is always false in PHP; the operands have different types.',
            $left->sort->describe(),
            $right->sort->describe(),
        ));
    }

    /**
     * `===` where an operand is an array. Two lists are identical when they have the same
     * count and an identical element at every key, which is exact for elements that compare
     * by value. For floats it is not: PHP answers true at once for the same array in memory,
     * so `[NAN] === [NAN]` is false but `$a === $a` is true for `$a = [NAN]`.
     */
    private function identicalArrays(Expr $expr, Term $left, Term $right): Term
    {
        $isMap = static fn (Sort $sort): bool => ($sort->isNullable() ? $sort->inner : $sort)?->isMap() === true;
        if ($isMap($left->sort) || $isMap($right->sort)) {
            return $this->identicalMaps($expr, $left, $right);
        }
        $isShape = static fn (Sort $sort): bool => ($sort->isNullable() ? $sort->inner : $sort)?->isShape() === true;
        if ($isShape($left->sort) || $isShape($right->sort)) {
            throw $this->reject($expr, $this->shapeIdentityRefusal());
        }
        if ($left->sort->isNullable() || $right->sort->isNullable()) {
            throw $this->reject($expr, sprintf(
                'A list that may be null (%s === %s) is not compared with === yet: check it with `!== null` first, then compare the lists.',
                $left->sort->describe(),
                $right->sort->describe(),
            ));
        }
        $isList = static fn (Sort $sort): bool => $sort->isList() || $sort->isEmptyList();
        if (!$isList($left->sort) || !$isList($right->sort)) {
            throw $this->reject($expr, sprintf(
                '%s === %s is always false in PHP; the operands have different types.',
                $left->sort->describe(),
                $right->sort->describe(),
            ));
        }

        if ($left->sort->isEmptyList() && $right->sort->isEmptyList()) {
            return Smt::bool(true);
        }
        // `$list === []` holds exactly when the list is empty, whatever its elements are.
        if ($left->sort->isEmptyList() || $right->sort->isEmptyList()) {
            $list = $left->sort->isEmptyList() ? $right : $left;

            return Smt::eq(Smt::listLength($list), Smt::int(0));
        }

        if (!$left->sort->equals($right->sort)) {
            throw $this->reject($expr, sprintf(
                'Lists of different element types (%s and %s) are not compared with ===: convert the elements first, or compare count() and the elements.',
                $left->sort->describe(),
                $right->sort->describe(),
            ));
        }

        $element = $left->sort->element ?? throw new LogicException('A list sort has an element sort.');
        $plain = $element->isNullable() && $element->inner !== null ? $element->inner : $element;
        if ($this->holdsMember($plain, 'float')) {
            throw $this->reject($expr, 'Lists of floats cannot be compared with ===: PHP first checks whether both are the same array in memory, so [NAN] === [NAN] is false while $a === $a is true for $a = [NAN]. Compare count() and the elements instead, such as count($a) === count($b) && $a[0] === $b[0].');
        }
        if ($plain->isShape()) {
            throw $this->reject($expr, $this->shapeIdentityRefusal());
        }
        $members = $plain->isUnion() ? array_map(static fn (UnionMember $member): Sort => $member->sort, $plain->union->members ?? []) : [$plain];
        foreach ($members as $member) {
            if ($member->kind === SortKind::Record) {
                throw $this->reject($expr, 'Lists of objects cannot be compared with ===: objects are compared by identity; compare the fields of the elements.');
            }
        }

        return Smt::listIdentical($this->encoding->define('list', $left), $this->encoding->define('list', $right));
    }

    /**
     * `===` where an operand is an `array<K, V>`: the same keys in the same order, with an identical value under each,
     * against another map of the same type, a literal such as `[\'kg\' => 1000]`, or `[]`. Like for lists, it is exact
     * only for values that compare by value.
     */
    private function identicalMaps(Expr $expr, Term $left, Term $right): Term
    {
        $describe = static fn (): string => sprintf('%s === %s', $left->sort->describe(), $right->sort->describe());
        if ($left->sort->isNullable() || $right->sort->isNullable()) {
            throw $this->reject($expr, sprintf(
                'An array that may be null (%s) is not compared with === yet: check it with `!== null` first, then compare the arrays.',
                $describe(),
            ));
        }
        $mapIsLeft = $left->sort->isMap();
        $map = $mapIsLeft ? $left : $right;
        $other = $mapIsLeft ? $right : $left;
        $element = $map->sort->element ?? throw new LogicException('A map sort has a value sort.');
        $refusal = $this->mapValueRefusal($element);
        if ($other->sort->isEmptyList()) {
            // Every empty array is identical to `[]`, whatever its values would be.
            return Smt::eq(Smt::mapLength($map), Smt::int(0));
        }
        if ($other->sort->isList()) {
            throw $this->reject($expr, sprintf('%s is not supported: a list and an array with keys are identical only when both are empty. Compare a list with a list, or compare count() and the values you need.', $describe()));
        }
        if ($other->sort->isShape()) {
            $order = $this->encoding->closedOrder($other);
            if ($order === null) {
                throw $this->reject($expr, $this->shapeIdentityRefusal());
            }
            if ($map->sort->key?->isString() !== true) {
                throw $this->reject($expr, sprintf('%s is always false in PHP: the keys of one are strings and the keys of the other are ints.', $describe()));
            }
            $keys = [];
            $values = [];
            foreach ($order as $key) {
                $field = Smt::shapeField($other, $key);
                if (!$this->canCoerceValue($field, $element)) {
                    throw $this->reject($expr, sprintf('Arrays of different value types (%s) are not compared with ===: convert the values first, or compare count() and the values you need.', $describe()));
                }
                $keys[] = Smt::stringLiteral($key);
                $values[] = $this->coerce($expr, $field, $element);
            }
            if ($refusal !== null) {
                throw $this->reject($expr, $refusal);
            }
            return Smt::mapIdenticalToLiteral($this->encoding->define('map', $map), $keys, $values);
        }
        if (!$other->sort->isMap() || !$map->sort->equals($other->sort)) {
            throw $this->reject($expr, sprintf('Arrays of different types (%s) are not compared with ===: convert them to one type, or compare count() and the values you need.', $describe()));
        }
        if ($refusal !== null) {
            throw $this->reject($expr, $refusal);
        }

        return Smt::mapIdentical($this->encoding->define('map', $left), $this->encoding->define('map', $right));
    }

    /**
     * Why `===` on arrays cannot compare values of this type, or null when it can.
     */
    private function mapValueRefusal(Sort $element): ?string
    {
        $plain = $element->isNullable() && $element->inner !== null ? $element->inner : $element;
        $sorts = $plain->isUnion() ? array_map(static fn (UnionMember $member): Sort => $member->sort, $plain->union->members ?? []) : [$plain];
        foreach ($sorts as $sort) {
            if ($sort->isFloat()) {
                return 'Arrays of floats cannot be compared with ===: PHP first checks whether both are the same array in memory, so [\'k\' => NAN] === [\'k\' => NAN] is false while $a === $a is true for $a = [\'k\' => NAN]. Compare count() and the values you need, such as count($a) === count($b) && $a[\'kg\'] === $b[\'kg\'].';
            }
            if ($sort->isShape()) {
                return $this->shapeIdentityRefusal();
            }
            if ($sort->kind === SortKind::Record) {
                return 'Arrays of objects cannot be compared with ===: objects are compared by identity; compare the fields of the values.';
            }
        }

        return null;
    }

    /**
     * PHP `==`, allowed only where it behaves like `===` or like numeric comparison.
     */
    private function looseEquals(Expr $expr, Term $left, Term $right): Term
    {
        $dates = $left->sort->isNull() || $right->sort->isNull() ? null : $this->instants($expr, $left, $right);
        if ($dates !== null) {
            return Smt::eq(...$dates);
        }
        if (($left->sort->isUnion() || $right->sort->isUnion()) && $this->numericOperand($left) && $this->numericOperand($right)) {
            return $this->lift([$left, $right], Smt::bool(true), fn (array $members): Term => $this->looseEquals($expr, $members[0], $members[1]));
        }
        foreach ([$left, $right] as $operand) {
            if (($operand->sort->isNullable() && $operand->sort->inner !== null ? $operand->sort->inner : $operand->sort)->isUnion()) {
                throw $this->reject($expr, sprintf('A value of type %s compared with == is compared with type juggling (1 == 1.0, "1e1" == "10"); use ===, which compares the type too.', $operand->sort->describe()));
            }
        }
        if ($left->sort->isArrayLike() || $right->sort->isArrayLike()) {
            throw $this->reject($expr, 'Arrays compared with == are compared loosely, with type juggling on every element ([1] == [true], [\'1e1\'] == [\'10\']); use === on lists and maps, or compare the elements.');
        }
        if ($left->sort->isNull() || $right->sort->isNull()) {
            throw $this->reject($expr, 'Comparing with null using == is true for 0, "" and false; use === null.');
        }
        if ($left->sort->isString() || $right->sort->isString()) {
            throw $this->reject($expr, 'Strings compared with == are compared numerically when both look like numbers; use ===.');
        }
        if ($left->sort->isNumeric() && $right->sort->isNumeric()) {
            if ($left->sort->isInt() && $right->sort->isInt()) {
                return Smt::eq($left, $right);
            }
            [$left, $right] = $this->promote($left, $right);

            return Smt::fpCompare('fp.eq', $left, $right);
        }
        if ($left->sort->isNullable() || $right->sort->isNullable() || $left->sort->kind === SortKind::Record) {
            throw $this->reject($expr, 'Use === with nullable values and compare the fields of objects.');
        }
        if (!$left->sort->equals($right->sort)) {
            throw $this->reject($expr, sprintf('Cannot compare %s with %s.', $left->sort->describe(), $right->sort->describe()));
        }

        return Smt::eq($left, $right);
    }

    private function concat(BinaryOp $expr, Term $left, Term $right): Term
    {
        return $this->encoding->define('s', Smt::concat($this->toPhpString($expr->left, $left), $this->toPhpString($expr->right, $right)));
    }

    /**
     * `"Ships in $days days"`: the parts, each converted to a string, concatenated.
     *
     * @param array<string, Term> $env
     */
    private function interpolate(Node\Scalar\InterpolatedString $expr, array $env, Term $pc): Term
    {
        $result = Smt::stringLiteral('');
        foreach ($expr->parts as $part) {
            $piece = $part instanceof Node\InterpolatedStringPart
                ? Smt::stringLiteral($part->value)
                : $this->toPhpString($part, $this->translate($part, $env, $pc));
            $result = $result->smt === '""' ? $piece : Smt::concat($result, $piece);
        }

        return $this->encoding->define('s', $result);
    }

    /**
     * What `.`, interpolation and `(string)` do to a value: a string is itself, an int
     * becomes its decimal digits with a leading `-` when negative, as `php_int_to_string`
     * defines. A float depends on the `precision` setting, so it is not modelled.
     *
     * @param bool $cast whether the conversion is a `(string)` cast, rather than `.` or an interpolation
     */
    private function toPhpString(Node $at, Term $term, bool $cast = false): Term
    {
        if ($term->sort->isString()) {
            return $term;
        }
        if ($term->sort->isInt()) {
            return Smt::call('php_int_to_string', Sort::string(), $term);
        }
        if ($this->unionHolds($term, ['int', 'string'])) {
            return $this->lift([$term], Smt::bool(true), fn (array $members): Term => $this->toPhpString($at, $members[0], $cast));
        }

        if (($term->sort->isNullable() && $term->sort->inner !== null ? $term->sort->inner : $term->sort)->isUnion()) {
            throw $this->reject($at, sprintf('A value of type %s cannot be %s: %s', $term->sort->describe(), $cast ? 'cast with (string)' : 'concatenated or interpolated', $this->unionRefusal($term->sort, $at, ['int', 'string'])));
        }
        throw $this->reject($at, $cast
            ? sprintf('(string) of a %s is not supported: only ints and strings are converted.', $term->sort->describe())
            : sprintf('Converting a %s to a string is not supported: only strings and ints can be concatenated or interpolated.', $term->sort->describe()));
    }

    /**
     * @param array<string, Term> $env
     */
    private function coalesce(BinaryOp\Coalesce $expr, array $env, Term $pc, bool $tail): Term
    {
        $this->rejectQuietListChain($expr->left, $env, $pc, '??');
        $read = $expr->left instanceof Expr\ArrayDimFetch && $expr->left->dim !== null ? $expr->left : null;
        if ($read !== null) {
            $base = $this->keyedBase($read, $this->translate($read->var, $env, $pc));
            if ($base->sort->isEmptyList()) {
                // `[]` has no key at all, but PHP still evaluates the key and checks its type before the lookup.
                $key = $this->translate($read->dim ?? throw new LogicException('A read has a key.'), $env, $pc);
                if (!$key->sort->isInt() && !$key->sort->isString()) {
                    $name = $key->sort->isFloat() || $key->sort->isBool() || $key->sort->isNull()
                        ? $this->wrongKey($base->sort, Sort::string(), $key->sort)
                        : sprintf('The key of an array must be an int or a string, not a %s.', $key->sort->describe());

                    throw $this->reject($read->dim, $name);
                }

                return $this->translateBranch($expr->right, $env, $pc, $tail);
            }
            if ($base->sort->isList() || $base->sort->isMap()) {
                return $this->coalesceListRead($expr, $this->elementPresence($read, $base, $env, $pc), $env, $pc, $tail);
            }
            $left = $this->arrayDimFetch($read, $env, $pc, $base);
        } else {
            $left = $this->translate($expr->left, $env, $pc);
        }

        if ($left->sort->isNull()) {
            return $this->translateBranch($expr->right, $env, $pc, $tail);
        }
        $inner = $left->sort->inner;
        if (!$left->sort->isNullable() || $inner === null) {
            return $left;
        }

        $left = $this->encoding->define('c', $left);
        $right = $this->translateBranch($expr->right, $env, Smt::all($pc, Smt::isNone($left)), $tail);
        if ($right->sort->isNever()) {
            $right = $this->encoding->fresh('unreached', $inner);
        }
        if ($right->sort->isEmptyList() && $this->canCoerce($right->sort, $inner)) {
            $right = $this->coerce($expr, $right, $inner);
        }

        if ($right->sort->isNull()) {
            return $left;
        }
        if ($right->sort->equals($inner)) {
            return Smt::ite(Smt::isNone($left), $right, Smt::unwrap($left));
        }
        if ($right->sort->equals($left->sort)) {
            return Smt::ite(Smt::isNone($left), $right, $left);
        }

        throw $this->reject($expr, sprintf(
            'The right side of ?? is a %s but the left side is a %s.',
            $right->sort->describe(),
            $left->sort->describe(),
        ));
    }

    /**
     * `$list[$i] ?? $default`, given whether the key is there and holds a value. On a
     * `list<?T>` an element that is `null` counts as missing, as in PHP.
     *
     * @param array{Term, Term} $read the condition that the element is set, and the element
     * @param array<string, Term> $env
     */
    private function coalesceListRead(BinaryOp\Coalesce $expr, array $read, array $env, Term $pc, bool $tail): Term
    {
        [$present, $value] = $read;
        $inner = $value->sort;

        $right = $this->translateBranch($expr->right, $env, Smt::all($pc, Smt::not($present)), $tail);
        if ($right->sort->isNever()) {
            $right = $this->encoding->fresh('unreached', $inner);
        }
        if ($right->sort->isEmptyList() && $this->canCoerce($right->sort, $inner)) {
            $right = $this->coerce($expr, $right, $inner);
        }

        $nullable = Sort::nullable($inner);
        if ($right->sort->isNull()) {
            $this->encoding->registerSort($nullable);

            return Smt::ite($present, Smt::some($value), Smt::none($nullable));
        }
        if ($right->sort->equals($inner)) {
            return Smt::ite($present, $value, $right);
        }
        if ($right->sort->equals($nullable)) {
            $this->encoding->registerSort($nullable);

            return Smt::ite($present, Smt::some($value), $right);
        }

        if ($inner->isUnion() && $this->canCoerceValue($right, $inner)) {
            return Smt::ite($present, $value, $this->coerce($expr, $right, $inner));
        }

        throw $this->reject($expr, sprintf(
            'The right side of ?? is a %s but the left side is a %s.',
            $right->sort->describe(),
            $inner->describe(),
        ));
    }

    /**
     * Whether `$list[$i]` is set, which is the key existing and the element not being `null`,
     * and the element itself without a safety obligation: `isset()` and `??` do not warn.
     *
     * @param array<string, Term> $env
     * @return array{Term, Term} the condition, and the element unwrapped when it is nullable
     */
    private function listPresence(Expr\ArrayDimFetch $read, Term $list, array $env, Term $pc): array
    {
        $index = $this->listIndex($read, $env, $pc);
        $element = $this->encoding->define('elem', Smt::listItem($list, $index));
        $exists = Smt::hasKey($list, $index);

        if ($element->sort->isNullable() && $element->sort->inner !== null) {
            return [
                $this->encoding->define('present', Smt::all($exists, Smt::not(Smt::isNone($element)))),
                Smt::unwrap($element),
            ];
        }

        return [$this->encoding->define('present', $exists), $element];
    }

    /**
     * {@see self::listPresence()} for a list, and the same for a map: the key is present and the value is not `null`.
     *
     * @param array<string, Term> $env
     * @return array{Term, Term}
     */
    private function elementPresence(Expr\ArrayDimFetch $read, Term $array, array $env, Term $pc): array
    {
        if ($array->sort->isList()) {
            return $this->listPresence($read, $array, $env, $pc);
        }

        $key = $this->mapKey($read, $array, $env, $pc);
        $element = $this->encoding->define('elem', Smt::mapValue($array, $key));
        $exists = Smt::mapHasKey($array, $key);

        if ($element->sort->isNullable() && $element->sort->inner !== null) {
            return [
                $this->encoding->define('present', Smt::all($exists, Smt::not(Smt::isNone($element)))),
                Smt::unwrap($element),
            ];
        }

        return [$this->encoding->define('present', $exists), $element];
    }

    /**
     * The index of a list read, which PHP would otherwise convert to a key: only an int is one.
     *
     * @param array<string, Term> $env
     */
    private function listIndex(Expr\ArrayDimFetch $read, array $env, Term $pc): Term
    {
        $dim = $read->dim ?? throw $this->reject($read, 'Cannot use [] for reading.');
        $index = $this->translate($dim, $env, $pc);
        if (!$index->sort->isInt()) {
            throw $this->reject($dim, sprintf(
                'The index of a list must be an int, not a %s: PHP converts some strings and floats to int keys, which is not modelled. Use an int index; for a float, check it and cast it with (int).',
                $index->sort->describe(),
            ));
        }

        return $this->encoding->define('idx', $index);
    }

    /**
     * @param array<string, Term> $env
     */
    private function ternary(Ternary $expr, array $env, Term $pc, bool $tail): Term
    {
        if ($expr->if === null) {
            throw $this->reject($expr, 'The short ternary "?:" relies on truthiness; write the condition explicitly.');
        }

        $condition = $this->translateBoolean($expr->cond, $env, $pc);
        $then = $this->translateBranch($expr->if, $this->narrow($expr->cond, true, $env), Smt::all($pc, $condition), $tail);
        $else = $this->translateBranch($expr->else, $this->narrow($expr->cond, false, $env), Smt::all($pc, Smt::not($condition)), $tail);
        [$then, $else] = $this->unify($expr, $then, $else);

        return Smt::ite($condition, $then, $else);
    }

    /**
     * @param array<string, Term> $env
     */
    private function match(Match_ $expr, array $env, Term $pc, bool $tail): Term
    {
        $subject = $this->translate($expr->cond, $env, $pc);
        $matchesTrue = $expr->cond instanceof ConstFetch && GlobalNames::keyword($expr->cond->name, $this->classes->namespace()) === 'true';

        /** @var list<array{Term, Term}> $arms */
        $arms = [];
        $default = null;
        $remaining = $pc;
        $remainingEnv = $env;

        foreach ($expr->arms as $arm) {
            if ($arm->conds === null) {
                $default = $arm;
                continue;
            }

            $matches = [];
            foreach ($arm->conds as $condition) {
                $candidate = $this->translate($condition, $remainingEnv, $remaining);
                if ($candidate->sort->isNever() && $remaining->isFalse() && $this->encoding->nulls->isSearching()) {
                    $matches[] = Smt::bool(false);
                    continue;
                }
                $this->requireStableIntegerType($expr, $expr->cond, $subject->sort, $condition, $candidate->sort);
                $matches[] = $this->identical($expr, $subject, $candidate);
            }
            // The arm runs when any of its conditions holds, so only a single condition
            // tells the body something; several are a disjunction, like `||`.
            $armEnv = $matchesTrue && count($arm->conds) === 1
                ? $this->narrow($arm->conds[0], true, $remainingEnv)
                : $remainingEnv;
            $armCondition = $this->encoding->define('arm', Smt::any(...$matches));

            $value = $this->translateBranch($arm->body, $armEnv, Smt::all($remaining, $armCondition), $tail);
            $arms[] = [$armCondition, $value];
            $remaining = Smt::all($remaining, Smt::not($armCondition));
            if ($matchesTrue) {
                foreach ($arm->conds as $condition) {
                    $remainingEnv = $this->narrow($condition, false, $remainingEnv);
                }
            }
        }

        if ($default !== null) {
            $fallback = $this->translateBranch($default->body, $remainingEnv, $remaining, $tail);
        } else {
            if ($arms === []) {
                throw $this->reject($expr, 'A match expression without arms is not supported.');
            }
            $this->obligate(ObligationKind::UnhandledMatch, $expr, $remaining, Smt::bool(false));
            $fallback = $arms[array_key_last($arms)][1];
        }

        $result = $fallback;
        foreach (array_reverse($arms) as [$armCondition, $value]) {
            [$value, $result] = $this->unify($expr, $value, $result);
            $result = Smt::ite($armCondition, $value, $result);
        }

        return $result;
    }

    /**
     * Brings two branch values to a common sort, lifting plain values and `null`
     * to a nullable when the other branch needs it.
     *
     * @return array{Term, Term}
     */
    private function unify(Node $at, Term $first, Term $second): array
    {
        foreach ([$first, $second] as $branch) {
            if ($branch->sort->containsNull() && !$branch->sort->isNull()) {
                throw $this->reject($at, sprintf('A %s with a null value cannot be chosen between branches: return it directly, or build it from values that have the type it will hold.', $branch->sort->describe()));
            }
        }

        if ($first->sort->equals($second->sort)) {
            return [$first, $second];
        }

        // A branch that throws has no value: any value of the other branch's type stands
        // for it, and the statement that holds the expression stops that path.
        if ($first->sort->isNever()) {
            return [$this->unreached($second), $second];
        }
        if ($second->sort->isNever()) {
            return [$first, $this->unreached($first)];
        }

        // A union is never inferred from two branches, but a branch that is a member of the union
        // the other branch has, or a smaller union, is that union.
        $holdsUnion = static fn (Sort $sort): bool => ($sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort)->isUnion();
        if ($holdsUnion($second->sort) && $this->canCoerceValue($first, $second->sort)) {
            return [$this->coerce($at, $first, $second->sort), $second];
        }
        if ($holdsUnion($first->sort) && $this->canCoerceValue($second, $first->sort)) {
            return [$first, $this->coerce($at, $second, $first->sort)];
        }

        // `[]` has no element type of its own: it takes the one of the other branch.
        if ($first->sort->isEmptyList() || $second->sort->isEmptyList()) {
            if ($first->sort->isEmptyList() && $this->canCoerce($first->sort, $second->sort)) {
                return [$this->coerce($at, $first, $second->sort), $second];
            }
            if ($second->sort->isEmptyList() && $this->canCoerce($second->sort, $first->sort)) {
                return [$first, $this->coerce($at, $second, $first->sort)];
            }

            throw $this->reject($at, sprintf(
                'Branches have different types (%s and %s).',
                $first->sort->describe(),
                $second->sort->describe(),
            ));
        }

        if ($first->sort->isNull() && !$second->sort->isNull()) {
            $target = $second->sort->isNullable() ? $second->sort : Sort::nullable($second->sort);

            return [$this->none($target), $this->coerce($at, $second, $target)];
        }
        if ($second->sort->isNull() && !$first->sort->isNull()) {
            $target = $first->sort->isNullable() ? $first->sort : Sort::nullable($first->sort);

            return [$this->coerce($at, $first, $target), $this->none($target)];
        }
        if ($first->sort->isNullable() && $first->sort->inner?->equals($second->sort) === true) {
            return [$first, $this->some($second)];
        }
        if ($second->sort->isNullable() && $second->sort->inner?->equals($first->sort) === true) {
            return [$this->some($first), $second];
        }

        throw $this->reject($at, sprintf(
            'Branches have different types (%s and %s).',
            $first->sort->describe(),
            $second->sort->describe(),
        ));
    }

    /**
     * A nullable value built from a literal, whose sort no declaration has registered yet.
     */
    private function none(Sort $nullable): Term
    {
        $this->encoding->registerSort($nullable);

        return Smt::none($nullable);
    }

    private function some(Term $value): Term
    {
        $wrapped = Smt::some($value);
        $this->encoding->registerSort($wrapped->sort);

        return $wrapped;
    }

    private function unreached(Term $like): Term
    {
        return $like->sort->isNull() ? $like : $this->encoding->fresh('unreached', $like->sort);
    }

    /**
     * `throw new E(...)` or `throw E::factory(...)`. The path ends here, which the statement translator applies,
     * and the throw must be allowed by a `#[Throws]` on that path.
     *
     * @param array<string, Term> $env
     */
    private function throwExpression(Expr\Throw_ $expr, array $env, Term $pc, bool $tail): Term
    {
        if ($this->throws === null) {
            throw $this->reject($expr, match (true) {
                $this->isContract => 'throw cannot appear in a contract.',
                default => 'throw is not supported in a method that a contract calls: the contract would have no value on that path.',
            });
        }
        if (!$tail) {
            throw $this->reject($expr, 'throw is only supported as a statement, or as a whole branch of match, ?: or ?? whose value is returned or assigned.');
        }

        $new = $expr->expr;
        if ($new instanceof StaticCall) {
            return $this->throwFromFactory($expr, $new, $env, $pc);
        }
        if (!$new instanceof New_) {
            throw $this->reject($expr, match (true) {
                $new instanceof Expr\MethodCall, $new instanceof Expr\NullsafeMethodCall => 'throw of the result of a method call is not supported: the class of the object is not known here. Use a static factory, `throw Exception::factory(...)`, or `throw new Exception(...)`.',
                default => 'Only `throw new Exception(...)` and `throw Exception::factory(...)` with a static factory are supported: the exception must be built where it is thrown, not taken from a variable or another expression.',
            });
        }
        if (!$new->class instanceof Name) {
            throw $this->reject($expr, 'The class of a thrown exception must be written by name: `new $class(...)` and anonymous classes are not supported.');
        }

        $className = $this->classes->resolve($new->class, $this->lineOf($expr));
        if (!$this->lookups->hasClass($className)) {
            throw $this->reject($expr, sprintf('Class %s cannot be resolved.', $className));
        }
        $class = $this->lookups->getClass($className);
        if (!$class->implementsInterface(\Throwable::class) || $class->isAbstract() || $class->isInterface()) {
            throw $this->reject($expr, sprintf('%s is not a concrete Throwable class.', $class->getDisplayName()));
        }

        // The constructors of Exception and Error only store their arguments. Any other
        // constructor runs code that the proof would not see.
        $constructor = $class->getNativeReflection()->getConstructor();
        if ($constructor === null || !in_array($constructor->getDeclaringClass()->getName(), [\Exception::class, \Error::class], true)) {
            throw $this->reject($expr, sprintf(
                'Cannot throw %s: its constructor is not the one of Exception or Error, so it can run code that is not verified.',
                $class->getDisplayName(),
            ));
        }

        $expected = ['message' => [Sort::string(), 'a string'], 'code' => [Sort::int(), 'an int'], 'previous' => null];
        $seen = [];
        foreach ($new->args as $position => $argument) {
            if (!$argument instanceof Arg || $argument->unpack) {
                throw $this->reject($expr, 'Argument unpacking is not supported.');
            }
            $name = $argument->name?->toString() ?? array_keys($expected)[$position] ?? null;
            if ($name === null || !array_key_exists($name, $expected) || isset($seen[$name])) {
                throw $this->reject($expr, sprintf('Invalid arguments for the constructor of %s.', $class->getDisplayName()));
            }
            $seen[$name] = true;

            $value = $this->translate($argument->value, $env, $pc);
            if ($expected[$name] === null) {
                if (!$value->sort->isNull()) {
                    throw $this->reject($expr, 'The previous exception can only be null here.');
                }
                continue;
            }
            if (!$value->sort->equals($expected[$name][0])) {
                throw $this->reject($expr, sprintf('The %s of an exception must be %s, not %s.', $name, $expected[$name][1], $value->sort->describe()));
            }
        }

        $this->obligate(ObligationKind::UnexpectedThrow, $expr, $pc, $this->throws->allowed($class), $this->throws->describeAllowed($class));
        $this->throws->record($pc);

        return Smt::never();
    }

    /**
     * `throw Exception::factory(...)`. The factory is a static method whose native return
     * type is the exception class. Its body is never read: the proof takes it that it
     * returns an instance of that class without throwing, and matches that class against
     * the `#[Throws]` declarations.
     *
     * @param array<string, Term> $env
     */
    private function throwFromFactory(Expr\Throw_ $expr, StaticCall $call, array $env, Term $pc): Term
    {
        if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
            throw $this->reject($expr, 'The class and the method of an exception factory must be written by name: `throw $class::make()` and `throw Exception::$method()` are not supported.');
        }
        if ($call->isFirstClassCallable()) {
            throw $this->reject($expr, 'First-class callable syntax builds a Closure, which cannot be thrown.');
        }
        $inliner = $this->requireInliner($call);
        $throws = $this->throws ?? throw new LogicException('A throw is only translated with the #[Throws] declarations.');

        $line = $this->lineOf($expr);
        $className = $this->classes->resolve($call->class, $line);
        if (!$this->lookups->hasClass($className)) {
            throw $this->reject($expr, sprintf('Class %s cannot be resolved.', $className));
        }
        $class = $this->lookups->getClass($className);
        $name = $call->name->toString();
        if (!$class->hasNativeMethod($name)) {
            throw $this->reject($expr, sprintf('%s has no method %s().', $class->getDisplayName(), $name));
        }

        $method = $class->getNativeMethod($name);
        $label = sprintf('%s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName());
        if (!$method->isStatic()) {
            throw $this->reject($expr, sprintf('%s is not a static method, so it needs an object that is not known here. Make it static, or build the exception with `new`.', $label));
        }
        if ($method->isAbstract()) {
            throw $this->reject($expr, sprintf('%s is abstract, so the body that runs is not known here. Call a concrete factory, or build the exception with `new`.', $label));
        }
        // PHPStan reports an inaccessible method too, but a proof must not rest on a call that throws.
        if (!$this->canAccess($method->getDeclaringClass(), $method->isPrivate(), $method->isPublic())) {
            throw $this->reject($expr, sprintf('%s is not accessible here.', $label));
        }

        // Only the native type is enforced by PHP: a PHPDoc `@return` is not a guarantee.
        $returned = $method->getOnlyVariant()->getNativeReturnType();
        $thrown = match (true) {
            $returned instanceof StaticType => $class,
            $returned->isObject()->yes() && count($returned->getObjectClassReflections()) === 1 => $returned->getObjectClassReflections()[0],
            default => null,
        };
        if ($thrown === null) {
            throw $this->reject($expr, sprintf(
                '%s returns %s, which is not a single exception class. Declare the exception class, `self` or `static` as its native return type (an interface, a union, a nullable type, `never` and a missing type are not supported).',
                $label,
                $returned instanceof MixedType && !$returned->isExplicitMixed() ? 'no declared type' : $returned->describe(VerbosityLevel::typeOnly()),
            ));
        }
        if ($thrown->isInterface() || !$thrown->implementsInterface(\Throwable::class)) {
            throw $this->reject($expr, sprintf(
                '%s returns %s, which is not an exception class: declare a class that implements Throwable as its native return type.',
                $label,
                $thrown->getDisplayName(),
            ));
        }
        $inheritor = $thrown->isFinalByKeyword() ? null : $throws->conditionOnASubclassOf($thrown, $this->lookups);
        if ($inheritor !== null) {
            throw $this->reject($expr, sprintf(
                '%s returns %s, which is not final: the object can be an instance of a subclass, and a #[Throws] with a `when` condition on %s depends on the class. Make %s final, or declare a final class as the return type.',
                $label,
                $thrown->getDisplayName(),
                $inheritor,
                $thrown->getDisplayName(),
            ));
        }

        $inliner->bindFactoryArguments($this, $call, $method, $call->args, $env, $pc, $line);


        $this->obligate(ObligationKind::UnexpectedThrow, $expr, $pc, $throws->allowed($thrown), $throws->describeAllowed($thrown));
        $throws->record($pc);

        return Smt::never();
    }

    /**
     * @param array<string, Term> $env
     */
    private function functionCall(FuncCall $call, array $env, Term $pc): Term
    {
        if (!$call->name instanceof Name) {
            throw $this->reject($call, 'Dynamic function calls are forbidden in verified methods.');
        }
        if ($call->isFirstClassCallable()) {
            throw $this->reject($call, 'First-class callable syntax is not supported.');
        }

        $namespace = $this->classes->namespace();
        $global = GlobalNames::globalName($call->name, $namespace);
        // all() and count_if() are not PHP functions either: they only exist in contracts.
        if ($global !== null && in_array(strtolower($global), ['all', 'count_if'], true)) {
            return $this->overKeys($call, strtolower($global) === 'all' ? 'all' : 'count_if', $env, $pc);
        }
        // implies() is not a PHP function: it only exists in contracts, which PHP never runs, so no
        // function of the namespace can shadow it.
        $name = $global !== null && strtolower($global) === 'implies'
            ? 'implies'
            : GlobalNames::globalFunction($this->lookups, $namespace, $call->name);
        if ($name === null) {
            throw $this->reject($call, sprintf(
                'Call to %s() is not part of the verified subset: purity cannot be established.',
                GlobalNames::shadowCandidate($call->name, $namespace) ?? GlobalNames::resolvedName($call->name, $namespace),
            ));
        }
        if ($name === 'in_array') {
            return $this->inArray($call, $env, $pc);
        }

        $arguments = [];
        foreach ($call->args as $argument) {
            if (!$argument instanceof Arg || $argument->unpack || $argument->name !== null) {
                throw $this->reject($call, 'Named arguments and argument unpacking are not supported.');
            }
            $arguments[] = $argument->value;
        }

        if ($name === 'implies') {
            return $this->implication($call, $arguments, $env, $pc);
        }
        if ($name === 'count') {
            return $this->count($call, $arguments, $env, $pc);
        }
        if ($name === 'array_sum') {
            return $this->arraySum($call, $arguments, $env, $pc);
        }
        if ($name === 'array_key_exists') {
            return $this->arrayKeyExists($call, $arguments, $env, $pc);
        }
        if ($name === 'trim') {
            return $this->trim($call, $arguments, $env, $pc);
        }
        if ($name === 'round') {
            return $this->round($call, $arguments, $env, $pc);
        }
        if ($this->isArrayFunction($name) || (in_array($name, ['min', 'max'], true) && count($arguments) === 1)) {
            throw $this->reject($call, sprintf('Call to %s() is not part of the verified subset: of the array functions, only count(), in_array(), array_key_exists() and array_sum() are supported. Visit the elements with foreach instead.', $name));
        }

        $arity = match ($name) {
            'abs', 'strlen', 'is_numeric', 'is_null', 'is_int', 'is_float', 'is_string', 'is_bool', 'is_nan', 'is_infinite', 'is_finite', 'floor', 'ceil', 'sqrt' => 1,
            'intdiv', 'min', 'max', 'str_starts_with', 'str_ends_with', 'str_contains' => 2,
            default => throw $this->reject($call, sprintf(
                'Call to %s() is not part of the verified subset: purity cannot be established.',
                $name,
            )),
        };

        $terms = $this->translateArguments($call, $arguments, $arity, $env, $pc);

        return match ($name) {
            'intdiv' => $this->intdiv($call, $terms, $pc),
            'min' => $this->extremum($call, '<=', $terms),
            'max' => $this->extremum($call, '>=', $terms),
            'abs' => $this->absolute($call, $terms, $pc),
            'strlen' => Smt::length($this->requireString($this->operand($call, 0), $terms[0])),
            'str_starts_with' => Smt::call('str.prefixof', Sort::bool(), $this->requireString($this->operand($call, 1), $terms[1]), $this->requireString($this->operand($call, 0), $terms[0])),
            'str_ends_with' => Smt::call('str.suffixof', Sort::bool(), $this->requireString($this->operand($call, 1), $terms[1]), $this->requireString($this->operand($call, 0), $terms[0])),
            'str_contains' => Smt::call('str.contains', Sort::bool(), $this->requireString($this->operand($call, 0), $terms[0]), $this->requireString($this->operand($call, 1), $terms[1])),
            'is_numeric' => $this->isNumeric($call, $terms[0]),
            'is_null' => $this->isNull($terms[0]),
            'is_int', 'is_float', 'is_string', 'is_bool' => $this->typePredicate($call, $name, $terms[0]),
            'is_nan' => $this->floatTest($call, $terms[0], static fn (Term $float): Term => Smt::fpIs('fp.isNaN', $float)),
            'is_infinite' => $this->floatTest($call, $terms[0], static fn (Term $float): Term => Smt::fpIs('fp.isInfinite', $float)),
            'is_finite' => $this->floatTest($call, $terms[0], static fn (Term $float): Term => Smt::not(Smt::any(Smt::fpIs('fp.isNaN', $float), Smt::fpIs('fp.isInfinite', $float)))),
            'floor' => $this->encoding->define('f', Smt::fpRound('RTN', $this->toFloat($this->operand($call, 0), $terms[0], 'floor() of a string'))),
            'ceil' => $this->encoding->define('f', Smt::fpRound('RTP', $this->toFloat($this->operand($call, 0), $terms[0], 'ceil() of a string'))),
            'sqrt' => $this->encoding->define('f', Smt::fpSqrt($this->toFloat($this->operand($call, 0), $terms[0], 'sqrt() of a string'))),
        };
    }

    /**
     * The expression of an argument of a call whose arguments were checked to be plain.
     */
    private function operand(FuncCall $call, int $index): Node
    {
        $argument = $call->args[$index] ?? null;
        return $argument instanceof Arg ? $argument->value : $call;
    }

    /**
     * is_int(), is_float(), is_string() and is_bool() as values.
     *
     * Integer arithmetic in a contract is mathematical, so the PHP type of such a result
     * (an int that overflows is a float) is not modelled: only paths and literals are asked.
     */
    private function typePredicate(FuncCall $call, string $name, Term $term): Term
    {
        $argument = $this->operand($call, 0);
        if ($this->isContract && $argument instanceof Expr && !$this->isPlainOperand($argument)) {
            throw $this->reject($call, sprintf(
                'Integer arithmetic in a contract is mathematical, so the PHP type of `%s` (an int that overflows becomes a float) is not modelled: apply %s() to a variable, to $result or to a property.',
                $this->printer->prettyPrintExpr($argument),
                $name,
            ));
        }
        return Smt::hasType($term, self::TYPE_PREDICATES[$name]);
    }

    /**
     * Allowlist: a variable, $result, a property chain, an element read, a call of a method, a constant or a literal.
     * Anything else may hold integer arithmetic (also inside match arms, array items or
     * sums of a list), whose PHP type is not modelled in a contract.
     */
    private function isPlainOperand(Expr $expr): bool
    {
        if ($expr instanceof Variable) {
            return is_string($expr->name);
        }
        if ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch) {
            return $expr->name instanceof Identifier && $this->isPlainOperand($expr->var);
        }
        if ($expr instanceof Expr\ArrayDimFetch) {
            return $expr->dim !== null && $this->isPlainOperand($expr->var) && $this->isPlainOperand($expr->dim);
        }
        if ($expr instanceof Expr\StaticPropertyFetch) {
            return false;
        }
        if ($expr instanceof Expr\MethodCall || $expr instanceof StaticCall) {
            // The value comes from a body, where an int that would overflow is reported.
            return true;
        }
        return $expr instanceof ConstFetch || $expr instanceof ClassConstFetch
            || $expr instanceof Int_ || $expr instanceof Float_ || $expr instanceof String_;
    }

    /**
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     * @return list<Term>
     */
    private function translateArguments(FuncCall $call, array $arguments, int $expected, array $env, Term $pc): array
    {
        if (count($arguments) !== $expected) {
            $function = $call->name instanceof Name ? $call->name->toString() : 'function';

            throw $this->reject($call, sprintf('%s() expects exactly %d argument(s) here.', $function, $expected));
        }

        return array_map(fn (Expr $argument): Term => $this->translate($argument, $env, $pc), $arguments);
    }

    /**
     * `all($list, fn (int $i): bool => ...)` and `count_if($list, fn (int $i): bool => ...)` in a contract: whether the
     * condition holds at every key of the list, and at how many keys it holds. The keys are expanded one by one up to a
     * bound N, taken like the bound of a foreach over the list, each under `$i < count($list)`; a `loopBound` obligation
     * says that the list has at most N elements, and checked first, it is assumed by the checks that follow. Where the
     * list could have more elements, the value is left unknown instead of the value of the first N keys, so that the
     * contract never says more than PHP would.
     *
     * @param 'all'|'count_if' $function
     * @param array<string, Term> $env
     */
    private function overKeys(FuncCall $call, string $function, array $env, Term $pc): Term
    {
        $example = sprintf('%s($result, fn (int $i): bool => $result[$i] >= 0)', $function);
        if (!$this->isContract) {
            throw $this->reject($call, sprintf('%s() exists only in contracts, such as #[Ensures(\'%s\')].', $function, $example));
        }
        $arguments = $call->args;
        $callback = $arguments[1] ?? null;
        $param = $callback instanceof Arg && $callback->value instanceof Expr\ArrowFunction ? ($callback->value->params[0] ?? null) : null;
        if (
            count($arguments) !== 2 || !$arguments[0] instanceof Arg || $arguments[0]->unpack || $arguments[0]->name !== null
            || !$callback instanceof Arg || $callback->unpack || $callback->name !== null || !$callback->value instanceof Expr\ArrowFunction
            || count($callback->value->params) !== 1 || $callback->value->byRef || $param === null || $param->byRef || $param->variadic
            || $param->default !== null || !$param->var instanceof Variable || !is_string($param->var->name)
            || ($param->type !== null && !($param->type instanceof Identifier && $param->type->toLowerString() === 'int'))
        ) {
            throw $this->reject($call, sprintf('%s() takes a list and an arrow function of one key, such as %s.', $function, $example));
        }
        $body = $callback->value->expr;
        $index = $param->var->name;
        if ($index === 'result' || $index === 'this') {
            throw $this->reject($call, sprintf('The key of %s() cannot be named $%s; use another name, such as $i.', $function, $index));
        }

        $subject = $arguments[0]->value;
        $list = $this->translate($subject, $env, $pc);
        if ($list->sort->isNullable()) {
            throw $this->reject($call, sprintf('%s() needs a list, and $%s may be null here: check it first with `!== null`.', $function, $this->describeSubject($subject)));
        }
        if ($list->sort->isEmptyList()) {
            return $function === 'all' ? Smt::bool(true) : Smt::int(0);
        }
        if (!$list->sort->isList()) {
            throw $this->reject($call, sprintf('%s() is only supported on a list, and its first argument has the type %s.', $function, $list->sort->describe()));
        }
        $loopBounds = $this->loopBounds ?? throw $this->reject($call, sprintf('%s() is only supported in the contracts of the verified method and of the methods it calls.', $function));
        [$bound, $origin] = $loopBounds->boundOf($subject);
        $refusal = $loopBounds->budgetRefusal($this->keyBounds, $bound);
        if ($refusal !== null) {
            throw $this->reject($call, str_replace(['This foreach would be unrolled', 'These nested loops would be unrolled'], [sprintf('This %s() would be expanded', $function), 'These nested all() and count_if() would be expanded'], $refusal));
        }

        $list = $this->encoding->define('keys', $list);
        $length = Smt::listLength($list);
        $parts = [];
        $this->keyBounds[] = $bound;
        try {
            for ($k = 0; $k < $bound; ++$k) {
                $present = Smt::compare('<', Smt::int($k), $length);
                // The copies of an obligation of the body, one per key, are reported once; a negative line marks a key.
                $this->encoding->enterIteration(-$this->lineOf($call), $k, $bound);
                try {
                    $holds = $this->translateBoolean($body, [...$env, $index => Smt::int($k)], Smt::all($pc, $present));
                } finally {
                    $this->encoding->leaveIteration();
                }
                $parts[] = $function === 'all'
                    ? Smt::implies($present, $holds)
                    : Smt::ite(Smt::all($present, $holds), Smt::int(1), Smt::int(0));
            }
        } finally {
            array_pop($this->keyBounds);
        }

        $printed = $this->printer->prettyPrintExpr($subject);
        $within = Smt::compare('<=', $length, Smt::int($bound));
        $this->encoding->require(new Obligation(
            ObligationKind::LoopBound,
            $this->lineOf($call),
            sprintf('count(%s) <= %d', $printed, $bound),
            $pc,
            $within,
            $this->calls,
            loop: new LoopBound($bound, $printed, $origin, self::isNameableInContract($subject), $function),
        ));

        $exact = $function === 'all'
            ? Smt::all(...$parts)
            : ($parts === [] ? Smt::int(0) : array_reduce(array_slice($parts, 1), static fn (Term $sum, Term $part): Term => Smt::arithmetic('+', $sum, $part), $parts[0]));
        $unknown = $this->encoding->fresh($function, $function === 'all' ? Sort::bool() : Sort::int());

        return $this->encoding->define($function, Smt::ite($within, $exact, $unknown));
    }

    /**
     * Whether a #[Requires] can bound the list: a parameter, or a property of one, not the result.
     */
    private static function isNameableInContract(Expr $list): bool
    {
        while ($list instanceof PropertyFetch) {
            $list = $list->var;
        }

        return $list instanceof Variable && is_string($list->name) && $list->name !== 'result';
    }

    /**
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     */
    private function round(FuncCall $call, array $arguments, array $env, Term $pc): Term
    {
        if (count($arguments) === 0 || count($arguments) > 3) {
            throw $this->reject($call, 'round() takes one to three arguments.');
        }

        [$min, $max] = $this->encoding->phpVersions();
        $algorithms = PhpRound::algorithms($min, $max);
        if ($algorithms === null) {
            throw $this->reject($call, sprintf(
                'round() is only supported when the code runs on PHP 8.3, 8.4 or 8.5, whose round() the extension reproduces release by release: its result changed in PHP 8.4 and again in PHP 8.4.26 and 8.5.11, and a version that is not released yet can change it again. The code here can run on PHP %s. Give the PHP versions an upper bound in composer.json, such as "php": "~8.3.0 || ~8.4.0 || ~8.5.0" or "8.4.*", or set phpVersion in the PHPStan configuration.',
                self::versionRange($min, $max),
            ));
        }

        $places = 0;
        $highest = in_array(PhpRound::PHP83, $algorithms, true) ? PhpRound::MAX_PLACES_83 : PhpRound::MAX_PLACES;
        if (count($arguments) >= 2) {
            $precision = $arguments[1];
            if (!$precision instanceof Int_ || $precision->value > $highest) {
                throw $this->reject($call, sprintf(
                    'The precision of round() must be an integer literal from 0 to %d%s, not `%s`.',
                    $highest,
                    $highest === PhpRound::MAX_PLACES ? '' : sprintf(' when the code can run on PHP 8.3, which computes log10() and pow() of the C library for a value below 1e-8 and a higher precision (up to %d on PHP 8.4 and 8.5)', PhpRound::MAX_PLACES),
                    $this->printer->prettyPrintExpr($precision),
                ));
            }
            $places = $precision->value;
        }

        if (count($arguments) === 3) {
            $this->requireDefaultRoundingMode($arguments[2], $min);
        }

        $value = $this->translate($arguments[0], $env, $pc);
        $this->requireNumber($arguments[0], $value, 'round() of a string');

        return $this->roundValue($call, $value, $places, $algorithms);
    }

    /**
     * The third argument of round() is accepted when it names the default mode, half away from zero, which every
     * version computes as without it: PHP_ROUND_HALF_UP, or RoundingMode::HalfAwayFromZero, which exists from PHP 8.4.
     */
    private function requireDefaultRoundingMode(Expr $mode, ?int $minVersion): void
    {
        $namespace = $this->classes->namespace();
        if ($mode instanceof ConstFetch && GlobalNames::globalName($mode->name, $namespace) === 'PHP_ROUND_HALF_UP') {
            if (GlobalNames::isGlobalConstant($this->lookups, $namespace, $mode->name)) {
                return;
            }

            throw $this->reject($mode, sprintf('PHP_ROUND_HALF_UP reads the constant %s of this namespace, not the built-in one. Write \PHP_ROUND_HALF_UP, or leave the mode out: it is the default.', GlobalNames::shadowCandidate($mode->name, $namespace) ?? 'PHP_ROUND_HALF_UP'));
        }
        if ($mode instanceof ClassConstFetch && $mode->class instanceof Name && $mode->name instanceof Identifier && $mode->name->toString() === 'HalfAwayFromZero'
            && strtolower(ltrim($this->classes->resolve($mode->class, $this->lineOf($mode)), '\\')) === 'roundingmode') {
            if ($minVersion === null || $minVersion < 80400) {
                throw $this->reject($mode, 'RoundingMode exists from PHP 8.4 on, and the code can run on PHP 8.3, where it is another class or none. Write PHP_ROUND_HALF_UP, or leave the mode out: it is the default.');
            }

            return;
        }

        throw $this->reject($mode, sprintf(
            'The rounding mode `%s` of round() is not supported: only the default mode, half away from zero, is modelled. Leave the mode out, or write PHP_ROUND_HALF_UP or RoundingMode::HalfAwayFromZero.',
            $this->printer->prettyPrintExpr($mode),
        ));
    }
    /**
     * round() of the PHP versions the code can run on. An int with a precision from 0 on is returned as a float,
     * untouched, by every version. When the versions have several algorithms, one unknown of the method picks one.
     *
     * @param non-empty-list<PhpRound::PHP*> $algorithms
     */
    private function roundValue(FuncCall $call, Term $value, int $places, array $algorithms): Term
    {
        if ($value->sort->isUnion()) {
            return $this->lift([$value], Smt::bool(true), fn (array $members): Term => $this->roundValue($call, $members[0], $places, $algorithms));
        }
        if (!$value->sort->isFloat()) {
            return $this->encoding->define('f', Smt::intToFloat($value));
        }

        $v = $this->encoding->define('r', $value);
        /** @var array<string, array{Term, list<int>}> $terms the result of each algorithm, the algorithms that give the same term together */
        $terms = [];
        foreach ($algorithms as $algorithm) {
            $term = PhpRound::term($algorithm, $v, $places);
            $terms[$term->smt][0] = $term;
            $terms[$term->smt][1][] = $algorithm;
        }
        $terms = array_values($terms);
        if (count($terms) === 1) {
            return $this->roundBounds($v, $this->encoding->define('f', $terms[0][0]), $places, $algorithms);
        }
        $chosen = $this->encoding->roundAlgorithm($algorithms);
        $result = $terms[0][0];
        foreach (array_slice($terms, 1) as [$term, $group]) {
            $result = Smt::ite(Smt::any(...array_map(static fn (int $algorithm): Term => Smt::eq($chosen, Smt::int($algorithm)), $group)), $term, $result);
        }

        return $this->roundBounds($v, $this->encoding->define('f', $result), $places, $algorithms);
    }

    /**
     * Asserts the bounds of {@see PhpRound::bounds()}: a theorem about the result, so it changes no answer, and it lets Z3
     * bound (int) round($x) without reasoning about every operation of round().
     *
     * @param non-empty-list<PhpRound::PHP*> $algorithms
     */
    private function roundBounds(Term $value, Term $rounded, int $places, array $algorithms): Term
    {
        $lemma = PhpRound::bounds($value, $rounded, $places, $algorithms);
        if ($lemma !== null) {
            $this->encoding->assert($lemma);
        }

        return $rounded;
    }

    /**
     * trim(): the characters it strips are read from its second argument, or are the default ones of the PHP versions
     * the code can run on. PHP 8.6 added the form feed to them.
     *
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     */
    private function trim(FuncCall $call, array $arguments, array $env, Term $pc): Term
    {
        if (count($arguments) === 0 || count($arguments) > 2) {
            throw $this->reject($call, 'trim() takes one or two arguments.');
        }
        if (count($arguments) === 2) {
            if (!$arguments[1] instanceof String_) {
                throw $this->reject($call, sprintf('The characters that trim() strips must be a string literal, not `%s`.', $this->printer->prettyPrintExpr($arguments[1])));
            }
            $characters = $arguments[1]->value;
            if (str_contains($characters, '..')) {
                throw $this->reject($call, 'trim() reads ".." in the characters to strip as a range, such as "a..z", which is not modelled. Write each character.');
            }
        } else {
            [$min, $max] = $this->encoding->phpVersions();
            $characters = match (true) {
                $max !== null && $max < 80600 => " \n\r\t\v\0",
                $min !== null && $min >= 80600 => " \f\n\r\t\v\0",
                default => throw $this->reject($call, sprintf(
                    'trim() without its second argument also strips the form feed "\f" from PHP 8.6 on, and the code here can run on PHP %s. Write the characters, as in trim($s, " \n\r\t\v\0"), or give the PHP versions an upper bound in composer.json, such as "php": "~8.3.0 || ~8.4.0 || ~8.5.0".',
                    self::versionRange($min, $max),
                )),
            };
        }
        $subject = $this->requireString($arguments[0], $this->translate($arguments[0], $env, $pc));

        return $this->encoding->trimmed($subject, $characters);
    }

    private static function versionRange(?int $min, ?int $max): string
    {
        $format = static fn (int $id): string => sprintf('%d.%d.%d', intdiv($id, 10000), intdiv($id, 100) % 100, $id % 100);

        return sprintf('%s to %s', $min === null ? 'any version' : $format($min), $max === null ? 'any later version' : $format($max));
    }

    /**
     * @param list<Term> $arguments
     */
    private function intdiv(FuncCall $call, array $arguments, Term $pc): Term
    {
        [$dividend, $divisor] = $arguments;
        $this->requireInt($this->operand($call, 0), $dividend);
        $this->requireInt($this->operand($call, 1), $divisor);
        $this->requireNonZero($call, $divisor, $pc);
        if (!$this->isConstant($divisor)) {
            $this->encoding->noteNonLinear('division', $this->printer->prettyPrintExpr($call));
        }

        return $this->checked(Smt::call('php_intdiv', Sort::int(), $dividend, $divisor), $call, $pc);
    }

    /**
     * @param '<='|'>=' $operator
     * @param list<Term> $arguments
     */
    private function extremum(FuncCall $call, string $operator, array $arguments): Term
    {
        [$first, $second] = $arguments;
        if (!$first->sort->isInt() || !$second->sort->isInt()) {
            $position = $this->holdsUnion($first->sort) ? 0 : ($this->holdsUnion($second->sort) ? 1 : null);
            throw $this->reject($call, 'min() and max() are only supported on ints: PHP orders NaN and mixed int/float arguments in a way that is not modelled.'
                . ($position === null ? '' : ' Here ' . $this->unionRefusal([$first, $second][$position]->sort, $this->operand($call, $position), ['int'])));
        }
        $first = $this->encoding->define('a', $first);
        $second = $this->encoding->define('b', $second);

        return Smt::ite(Smt::compare($operator, $first, $second), $first, $second);
    }

    /**
     * @param list<Term> $arguments
     */
    private function absolute(FuncCall $call, array $arguments, Term $pc): Term
    {
        [$value] = $arguments;
        if ($value->sort->isFloat()) {
            return Smt::fpUnary('fp.abs', $value);
        }
        if ($this->unionHolds($value, ['int', 'float'])) {
            return $this->lift([$value], $pc, fn (array $members, Term $memberPc): Term => $this->absolute($call, [$members[0]], $memberPc));
        }


        $this->requireInt($this->operand($call, 0), $value);
        $value = $this->encoding->define('a', $value);

        return $this->checked(
            Smt::ite(Smt::compare('>=', $value, Smt::int(0)), $value, Smt::negate($value)),
            $call,
            $pc,
        );
    }

    /**
     * The conclusion is read under the premise, so `implies($x !== null, $x > 0)` type-checks.
     *
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     */
    private function implication(FuncCall $call, array $arguments, array $env, Term $pc): Term
    {
        if (!$this->isContract) {
            throw $this->reject($call, 'implies() only exists inside contract expressions.');
        }
        if (count($arguments) !== 2) {
            throw $this->reject($call, 'implies() expects exactly 2 argument(s) here.');
        }

        $premise = $this->translateBoolean($arguments[0], $env, $pc);
        $conclusion = $this->translateBoolean(
            $arguments[1],
            $this->narrow($arguments[0], true, $env),
            Smt::all($pc, $premise),
        );

        return Smt::implies($premise, $conclusion);
    }

    /**
     * `in_array($needle, [a, b, c], $strict)` is `$needle === a || ...` when strict, and
     * `$needle == a || ...` otherwise, which is what PHP computes element by element.
     * The haystack must be a list literal, or a class constant holding one.
     *
     * @param array<string, Term> $env
     */
    private function inArray(FuncCall $call, array $env, Term $pc): Term
    {
        $slots = ['needle' => null, 'haystack' => null, 'strict' => null];
        foreach ($call->args as $position => $argument) {
            if (!$argument instanceof Arg || $argument->unpack) {
                throw $this->reject($call, 'Argument unpacking is not supported.');
            }
            $slot = $argument->name?->toString() ?? array_keys($slots)[$position] ?? null;
            if ($slot === null || !array_key_exists($slot, $slots) || $slots[$slot] !== null) {
                throw $this->reject($call, 'in_array() takes a needle, a haystack and an optional strict flag.');
            }
            $slots[$slot] = $argument->value;
        }
        if ($slots['needle'] === null || $slots['haystack'] === null) {
            throw $this->reject($call, 'in_array() takes a needle, a haystack and an optional strict flag.');
        }

        $strict = false;
        if ($slots['strict'] !== null) {
            $flag = $this->translate($slots['strict'], $env, $pc);
            if (!$flag->isTrue() && !$flag->isFalse()) {
                throw $this->reject($call, 'The strict argument of in_array() must be the literal true or false.');
            }
            $strict = $flag->isTrue();
        }

        $needle = $this->translate($slots['needle'], $env, $pc);
        if ($needle->sort->containsNull() && !$needle->sort->isNull()) {
            throw $this->reject($call, sprintf('The needle of in_array() cannot be a %s with a null value inside it.', $needle->sort->describe()));
        }
        $needle = $this->encoding->define('needle', $needle);
        $literalHaystack = $slots['haystack'] instanceof Expr\Array_ || $slots['haystack'] instanceof ClassConstFetch;
        $haystack = $literalHaystack ? null : $this->translate($slots['haystack'], $env, $pc);
        $literalElements = $literalHaystack ? $this->listElements($slots['haystack'], $env, $pc) : null;
        if ($strict) {
            $this->requireStableNeedle($call, $slots['needle'], $needle, $slots['haystack'], $haystack, $literalElements);
        }
        if (!$strict && !in_array($needle->sort->kind, [SortKind::Int, SortKind::Float, SortKind::Bool, SortKind::Enum], true)) {
            throw $this->reject($call, sprintf(
                'in_array() without strict: true compares with ==, which juggles a %s; pass true as the third argument.',
                $needle->sort->describe(),
            ));
        }

        if ($haystack !== null) {
            return $this->inArrayOfList($call, $needle, $strict, $haystack);
        }

        $matches = [];
        foreach ($literalElements ?? [] as $element) {
            $matches[] = $strict
                ? $this->identical($call, $needle, $element)
                : $this->looseEquals($call, $needle, $element);
        }

        return Smt::any(...$matches);
    }

    /**
     * A strict in_array() compares the type of the needle with the type of each element.
     *
     * @param list<Term>|null $literalElements the translated elements of a literal haystack
     */
    private function requireStableNeedle(FuncCall $call, Expr $needleExpr, Term $needle, Expr $haystack, ?Term $haystackTerm, ?array $literalElements): void
    {
        if (!$this->isContract) {
            return;
        }
        if ($literalElements !== null) {
            foreach ($literalElements as $index => $element) {
                $item = $haystack instanceof Expr\Array_ ? ($haystack->items[$index] ?? null)?->value : null;
                $this->requireStableIntegerType($call, $needleExpr, $needle->sort, $item, $element->sort);
            }
            return;
        }
        $element = $haystackTerm?->sort->element;
        if ($element !== null) {
            $this->requireStableIntegerType($call, $needleExpr, $needle->sort, null, $element);
        }
    }

    /**
     * `in_array($needle, $list, $strict)` where `$list` is a list-valued expression: some key
     * below `count($list)` whose element equals the needle, with `===` or `==` as PHP does it
     * element by element (IEEE equality for floats, so NAN is never found and -0.0 equals 0.0).
     * The needle must have the element sort, once a nullable is lifted, so that `==` between
     * the two is as exact as `===`.
     */
    private function inArrayOfList(FuncCall $call, Term $needle, bool $strict, Term $list): Term
    {
        if ($list->sort->isShape() && $this->encoding->closedOrder($list) !== null) {
            $list = $this->closedToMap($call, $list);
        }
        if ($list->sort->isShape()) {
            throw $this->reject($call, 'in_array() is only supported on a list or a list literal, not on an array shape; compare the values, such as $x === $totals[\'net\'] || $x === $totals[\'vat\'].');
        }
        if ($list->sort->isNullable() && ($list->sort->inner?->isList() === true || $list->sort->inner?->isMap() === true)) {
            throw $this->reject($call, sprintf('in_array() needs %s, not a %s, which may be null here: PHP throws a TypeError for in_array() on null. Check it first with `!== null`.', $list->sort->inner->isList() ? 'a list' : 'an array', $list->sort->describe()));
        }
        if ($list->sort->isEmptyList()) {
            return Smt::bool(false);
        }
        $element = $list->sort->element;
        if ((!$list->sort->isList() && !$list->sort->isMap()) || $element === null) {
            throw $this->reject($call, self::IN_ARRAY_HAYSTACK);
        }
        // A list written out, such as the one a method returns, is compared element by element: Z3 decides that without a
        // quantifier, which it may give up on when it looks for a counterexample.
        $literal = $this->encoding->literalElements($list);
        $contains = match (true) {
            $literal !== null => static fn (Term $_, callable $matches): Term => Smt::any(...array_map($matches, $literal)),
            $list->sort->isMap() => Smt::mapContains(...),
            default => Smt::listContains(...),
        };

        $plain = $element->isNullable() && $element->inner !== null ? $element->inner : $element;
        $objects = $plain->isUnion()
            ? array_filter($plain->union->members ?? [], static fn (UnionMember $member): bool => $member->sort->kind === SortKind::Record)
            : [];
        if ($plain->kind === SortKind::Record || $plain->isShape() || $objects !== []) {
            throw $this->reject($call, sprintf(
                'in_array() on a list of %s compares them by identity with strict: true and property by property without it, which is not modelled; compare a field instead.',
                $plain->isShape() ? 'array shapes' : 'objects',
            ));
        }
        if (!$strict && $element->isNullable()) {
            throw $this->reject($call, sprintf(
                'in_array() without strict: true compares with ==, which juggles a %s (null == 0 is true); pass true as the third argument.',
                $element->describe(),
            ));
        }

        $list = $this->encoding->define('list', $list);
        if ($strict && $needle->sort->isUnion() && $needle->sort->union !== null && !$element->isNullable() && !$element->isUnion() && !$needle->sort->equals($element)) {
            // A needle that is one member of a union is found where an element is identical to its payload; another member's type is never an element.
            $parts = [];
            foreach ($needle->sort->union->members as $position => $member) {
                $item = match (true) {
                    $member->literal !== null && $element->isBool() => static fn (Term $candidate): Term => $member->literal ? $candidate : Smt::not($candidate),
                    $member->hasPayload() && $member->sort->equals($element) => static fn (Term $candidate): Term => Smt::phpEquals($candidate, Smt::unionPayload($needle, $position)),
                    default => null,
                };
                if ($item !== null) {
                    $parts[] = Smt::all(Smt::unionIs($needle, $position), $contains($list, $item));
                }
            }

            if ($parts === []) {
                throw $this->reject($call, sprintf(
                    'in_array() with strict: true never finds a %s in a %s: no member of the needle\'s type can be an element of the list. Compare with a needle of the element type instead.',
                    $needle->sort->describe(),
                    $list->sort->describe(),
                ));
            }
            return Smt::any(...$parts);
        }
        $matches = match (true) {
            $needle->sort->equals($element) => static fn (Term $item): Term => Smt::phpEquals($item, $needle),
            $element->isNullable() && $needle->sort->isNull() => static fn (Term $item): Term => Smt::isNone($item),
            $element->isNullable() && $element->inner !== null && $needle->sort->equals($element->inner) => static fn (Term $item): Term => Smt::phpEquals($item, Smt::some($needle)),
            $needle->sort->isNullable() && $needle->sort->inner !== null && $needle->sort->inner->equals($element) => static fn (Term $item): Term => Smt::phpEquals(Smt::some($item), $needle),
            default => throw $this->reject($call, sprintf(
                'in_array() needs a needle of the element type of the list: got %s for a %s. Convert the needle first, such as (float) $x.',
                $needle->sort->describe(),
                $list->sort->describe(),
            )),
        };

        return $contains($list, $matches);
    }

    /**
     * @param array<string, Term> $env
     * @return list<Term>
     */
    private function listElements(Expr $list, array $env, Term $pc): array
    {
        if ($list instanceof ClassConstFetch) {
            [$value, $label] = $this->constantValue($list);
            if (!is_array($value)) {
                throw $this->reject($list, sprintf('Constant %s does not hold a single array literal.', $label));
            }

            return array_values(array_map(
                fn (mixed $element): Term => $this->literalOfValue($list, $element, sprintf('An element of %s', $label)),
                $value,
            ));
        }

        if (!$list instanceof Expr\Array_) {
            throw $this->reject($list, self::IN_ARRAY_HAYSTACK);
        }

        $elements = [];
        foreach ($list->items as $item) {
            if ($item->key !== null || $item->byRef || $item->unpack) {
                throw $this->reject($list, 'in_array() is only supported on a list literal without keys, references or spreads.');
            }
            $elements[] = $this->translate($item->value, $env, $pc);
        }

        return $elements;
    }

    private function isNull(Term $term): Term
    {
        return match (true) {
            $term->sort->isNull() => Smt::bool(true),
            $term->sort->isNullable() => Smt::isNone($term),
            default => Smt::bool(false),
        };
    }

    /**
     * `is_nan()`, `is_infinite()` and `is_finite()`: a float, or an `int|float` union, whose int member PHP
     * converts to a float for the `float` parameter.
     *
     * @param callable(Term): Term $test
     */
    private function floatTest(FuncCall $call, Term $term, callable $test): Term
    {
        $at = $this->operand($call, 0);
        if ($this->unionHolds($term, ['int', 'float'])) {
            return $this->lift([$term], Smt::bool(true), fn (array $members): Term => $test($this->toFloat($at, $members[0])));
        }
        return $test($this->requireFloat($at, $term));
    }
    /**
     * `is_numeric($x)`, exact and without conversion: an int or a float is numeric, a string is when it matches
     * what PHP reads as a number, a bool, null or the literal `false` or `true` never is. It narrows nothing.
     */
    private function isNumeric(FuncCall $call, Term $term): Term
    {
        $nullable = $term->sort->isNullable() && $term->sort->inner !== null;
        $value = $nullable ? Smt::unwrap($term) : $term;
        $of = function (Sort $sort, ?Term $payload) use ($call): Term {
            return match (true) {
                $payload === null || $sort->isBool() => Smt::bool(false),
                $sort->isNumeric() => Smt::bool(true),
                $sort->isString() => Smt::isNumericString($payload),
                default => throw $this->reject($call, sprintf('is_numeric() is only supported on ints, floats, strings, bools and unions of them, not on a %s.', $sort->describe())),
            };
        };
        if ($term->sort->isNull()) {
            return Smt::bool(false);
        }
        if ($value->sort->isUnion() && $value->sort->union !== null) {
            $cases = [];
            foreach ($value->sort->union->members as $position => $member) {
                $cases[] = Smt::all(Smt::unionIs($value, $position), $of($member->sort, $member->hasPayload() ? Smt::unionPayload($value, $position) : null));
            }
            $result = Smt::any(...$cases);
        } else {
            $result = $of($value->sort, $value);
        }
        return $nullable ? Smt::all(Smt::not(Smt::isNone($term)), $result) : $result;
    }


    /**
     * An enum case, or a class constant whose value {@see ConstantEvaluator} computes as PHP does: one
     * scalar, one enum case or one array of them, which is then inlined as a literal.
     *
     * @param array<string, Term> $env
     */
    private function classConstant(ClassConstFetch $expr, array $env, Term $pc): Term
    {
        if ($expr->class instanceof Name && $expr->name instanceof Identifier && $expr->name->toLowerString() !== 'class') {
            $enum = $this->enums->find($this->classes->resolveStatically($expr->class, $this->lineOf($expr)));
            if ($enum !== null && array_key_exists($expr->name->toString(), $enum->cases)) {
                try {
                    $this->enums->evaluator()->enumCase($enum->className, $expr->name->toString(), $this->loaded);
                } catch (ConstantRefusal $refusal) {
                    throw $this->reject($expr, $refusal->getMessage());
                }

                return $this->enumCaseTerm($enum, $expr->name->toString());
            }
        }

        [$value, $label] = $this->constantValue($expr);

        if (is_array($value)) {
            return $this->arrayLiteral($this->tableLiteral($expr, $value, $label), $env, $pc);
        }

        return $this->literalOfValue($expr, $value, 'Constant ' . $label);
    }

    /**
     * A constant array as an array literal: a list when its keys are 0, 1, 2…, otherwise its keys in the
     * order PHP keeps them. Every value is a scalar or an enum case (literalOfValue() refuses the rest), so
     * the literal goes through the rules of any literal, and a dynamic key on it reads a closed table.
     *
     * @param array<int|string, mixed> $array
     */
    private function tableLiteral(ClassConstFetch $at, array $array, string $label): Expr\Array_
    {
        $isList = array_is_list($array);
        $items = [];
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                throw $this->reject($at, sprintf('An element of %s is an array: only a table of ints, floats, strings, bools, null or enum cases is supported, not a table of arrays.', $label));
            }
            $this->literalOfValue($at, $value, sprintf('An element of %s', $label));
            $keyNode = null;
            if (!$isList) {
                $keyNode = is_int($key) ? new Int_($key) : new String_($key);
                $keyNode->setAttributes($at->getAttributes());
            }
            $item = new ArrayItem($this->literalNode($at, $value), $keyNode);
            $item->setAttributes($at->getAttributes());
            $items[] = $item;
        }

        $literal = new Expr\Array_($items);
        $literal->setAttributes($at->getAttributes());

        return $literal;
    }

    /**
     * The expression that holds a scalar or an enum case of a constant, for a value that literalOfValue()
     * accepted. A float keeps its exact bits, which no source text gives for -0.0, NAN or INF.
     */
    private function literalNode(ClassConstFetch $at, mixed $value): Expr
    {
        $node = match (true) {
            $value instanceof EnumCaseValue => new ClassConstFetch(new Name\FullyQualified($value->enum), new Identifier($value->case)),
            is_int($value) => new Int_($value),
            is_float($value) => new Float_($value),
            is_string($value) => new String_($value),
            default => new ConstFetch(new Name\FullyQualified(match (true) {
                $value === null => 'null',
                $value === true => 'true',
                default => 'false',
            })),
        };
        $node->setAttributes($at->getAttributes());
        if ($node instanceof Float_) {
            $node->setAttribute('contractsExactFloat', true);
        }

        return $node;
    }

    /**
     * A single scalar or a single enum case, as a literal.
     */
    private function literalOfValue(Expr $at, mixed $value, string $subject): Term
    {
        if ($value instanceof EnumCaseValue) {
            $caseEnum = $this->enums->find($value->enum);
            if ($caseEnum !== null && array_key_exists($value->case, $caseEnum->cases)) {
                return $this->enumCaseTerm($caseEnum, $value->case);
            }
            throw $this->reject($at, sprintf(
                '%s holds the enum case %s, which the extension cannot model: %s',
                $subject,
                $value->describe(),
                $this->enums->refusal($value->enum) ?? sprintf('the enum has no such case in the types PHPStan gives it. Read the case from the enum %s directly.', $value->enum),
            ));
        }

        return match (true) {
            is_int($value) => Smt::int($value),
            is_float($value) => Smt::floatLiteral($value),
            is_string($value) => Smt::stringLiteral($value),
            is_bool($value) => Smt::bool($value),
            $value === null => Smt::nullLiteral(),
            default => throw $this->reject($at, sprintf(
                '%s holds %s; only constants holding a single int, float, string, bool or enum case are supported.',
                $subject,
                PhpValues::noun($value),
            )),
        };
    }

    /**
     * The value of a class constant, as {@see ConstantEvaluator} computes it from its initializer.
     *
     * @return array{mixed, string}
     */
    private function constantValue(ClassConstFetch $expr): array
    {
        if (!$expr->class instanceof Name || !$expr->name instanceof Identifier) {
            throw $this->reject($expr, 'Dynamic class constant access is forbidden in verified methods.');
        }

        $name = $expr->name->toString();
        if (strtolower($name) === 'class') {
            throw $this->reject($expr, 'Class name constants (::class) are not part of the verified subset.');
        }

        // Late static binding is checked below, per constant: a final constant is safe even on a non-final class.
        $className = $this->classes->resolveStatically($expr->class, $this->lineOf($expr));
        $enum = $this->enums->find($className);

        if (!$this->lookups->hasClass($className)) {
            throw $this->reject($expr, sprintf('Class %s cannot be resolved.', $className));
        }
        $class = $this->lookups->getClass($className);
        if (!$class->hasConstant($name)) {
            throw $this->reject($expr, $enum !== null
                ? sprintf('Enum %s has no case %s.', $enum->shortName(), $name)
                : sprintf('Class %s has no constant %s.', $class->getDisplayName(), $name));
        }

        $constant = $class->getConstant($name);
        $label = sprintf('%s::%s', $class->getDisplayName(), $name);

        if ($this->classes->isLateStatic($expr->class) && !$this->classes->declaringClassIsFinal() && !$constant->isFinalByKeyword()) {
            throw $this->reject($expr, sprintf(
                'static::%s is late bound: a subclass of %s can override the constant. Use self::%s, or make the class or the constant final.',
                $name,
                $class->getDisplayName(),
                $name,
            ));
        }
        if (!$this->canAccess($constant->getDeclaringClass(), $constant->isPrivate(), $constant->isPublic())) {
            throw $this->reject($expr, sprintf('Constant %s is not accessible here.', $label));
        }

        try {
            return [$this->enums->evaluator()->classConstant($class->getName(), $name, $this->loaded), $label];
        } catch (ConstantRefusal $refusal) {
            throw $this->reject($expr, $refusal->getMessage());
        }
    }

    /**
     * The value of a float literal as PHP's lexer reads its source text; php-parser's own value differs
     * for hex, octal and binary literals over PHP_INT_MAX. A literal built from a constant's value keeps
     * that value.
     */
    private function floatValue(Float_ $expr): float
    {
        if ($expr->getAttribute('contractsExactFloat') === true) {
            return $expr->value;
        }
        try {
            return PhpValues::floatLiteral($expr, 'The float literal');
        } catch (ConstantRefusal $refusal) {
            throw $this->reject($expr, $refusal->getMessage());
        }
    }

    /**
     * A contract is parsed by the extension only, so a `\u{` escape PHP rejects with a parse error would
     * otherwise be read as php-parser's bytes.
     */
    private function stringValue(String_ $expr): string
    {
        $raw = $expr->getAttribute('rawValue');
        $kind = $expr->getAttribute('kind');
        if (is_string($raw) && ($kind === String_::KIND_DOUBLE_QUOTED || $kind === String_::KIND_HEREDOC) && PhpValues::invalidEscape($raw) !== null) {
            throw $this->reject($expr, InitializerInterpreter::invalidEscape(sprintf('The string %s', $raw))->getMessage());
        }

        return $expr->value;
    }

    private function enumCaseTerm(EnumSort $enum, string $case): Term
    {
        $sort = Sort::enum($enum);
        $this->encoding->registerSort($sort);

        return Smt::symbol($enum->constructorOf($case), $sort);
    }

    /**
     * PHPStan reports an inaccessible constant too, but a proof must not rest on code that throws.
     */
    private function canAccess(ClassReflection $owner, bool $isPrivate, bool $isPublic): bool
    {
        if ($isPublic) {
            return true;
        }

        $here = $this->classes->declaringClass();
        if ($here === null) {
            return false;
        }
        if ($isPrivate) {
            return $here->getName() === $owner->getName();
        }

        return $here->getName() === $owner->getName()
            || $here->isSubclassOfClass($owner)
            || $owner->isSubclassOfClass($here);
    }

    /**
     * `Enum::from($v)` and `Enum::tryFrom($v)`.
     *
     * @param array<string, Term> $env
     */
    private function staticCall(StaticCall $expr, array $env, Term $pc, bool $tail): Term
    {
        if (!$expr->class instanceof Name || !$expr->name instanceof Identifier) {
            throw $this->reject($expr, 'Dynamic static calls are forbidden in verified methods.');
        }

        $method = strtolower($expr->name->toString());
        $enum = null;
        if ($method === 'from' || $method === 'tryfrom') {
            $className = $this->classes->resolveStatically($expr->class, $this->lineOf($expr));
            $refusal = $this->enums->refusal($className);
            if ($refusal !== null) {
                throw $this->reject($expr, sprintf('%s::%s() is not supported: %s', $className, $expr->name->toString(), $refusal));
            }
            $enum = $this->enums->find($className);
        }

        // A pure enum has no built-in from(), but may declare a static method of that name.
        if ($enum !== null && !$enum->backed) {
            if (!$this->lookups->getClass($enum->className)->hasNativeMethod($expr->name->toString())) {
                throw $this->reject($expr, sprintf('%s is not a backed enum, so it has no %s().', $enum->shortName(), $expr->name->toString()));
            }
            $enum = null;
        }

        if ($enum === null) {
            return $this->inline(
                $expr,
                $this->classes->resolveStatically($expr->class, $this->lineOf($expr)),
                $expr->name->toString(),
                null,
                $this->classes->isLateStatic($expr->class),
                $env,
                $pc,
                $tail,
            );
        }
        if ($enum->backingType === null) {
            throw $this->reject($expr, sprintf('%s::%s() is not supported: %s', $enum->shortName(), $expr->name->toString(), $enum->unmodelledBacking));
        }

        $argument = $expr->args[0] ?? null;
        if (count($expr->args) !== 1 || !$argument instanceof Arg || $argument->unpack || $argument->name !== null) {
            throw $this->reject($expr, sprintf('%s() expects exactly one positional argument.', $expr->name->toString()));
        }

        try {
            $this->enums->evaluator()->enumUse($enum->className, $this->loaded);
        } catch (ConstantRefusal $refusal) {
            throw $this->reject($expr, sprintf('%s::%s() is not supported: %s', $enum->shortName(), $expr->name->toString(), $refusal->getMessage()));
        }

        $value = $this->translate($argument->value, $env, $pc);
        $expected = $enum->backingType === 'int' ? Sort::int() : Sort::string();
        if (!$value->sort->equals($expected)) {
            throw $this->reject($expr, sprintf('%s::%s() expects a %s.', $enum->shortName(), $expr->name->toString(), $expected->describe()));
        }
        $value = $this->encoding->define('v', $value);

        $sort = Sort::enum($enum);
        $this->encoding->registerSort($sort);
        $nullable = Sort::nullable($sort);
        $this->encoding->registerSort($nullable);

        $matches = [];
        foreach ($enum->cases as $case => $backing) {
            $literal = is_int($backing) ? Smt::int($backing) : Smt::stringLiteral((string) $backing);
            $matches[(string) $case] = Smt::eq($value, $literal);
        }

        if ($method === 'from') {
            $this->obligate(ObligationKind::InvalidEnumValue, $expr, $pc, Smt::any(...array_values($matches)));
            $result = Smt::symbol($enum->constructorOf((string) array_key_last($enum->cases)), $sort);
            foreach (array_reverse($matches, true) as $case => $match) {
                $result = Smt::ite($match, Smt::symbol($enum->constructorOf((string) $case), $sort), $result);
            }

            return $result;
        }

        $result = Smt::none($nullable);
        foreach (array_reverse($matches, true) as $case => $match) {
            $result = Smt::ite($match, Smt::some(Smt::symbol($enum->constructorOf((string) $case), $sort)), $result);
        }

        return $result;
    }

    /**
     * `$object->method(...)` on an enum case or a data object.
     *
     * @param array<string, Term> $env
     */
    private function methodCall(Expr\MethodCall $expr, array $env, Term $pc, bool $tail): Term
    {
        if (!$expr->name instanceof Identifier) {
            throw $this->reject($expr, 'Dynamic method calls are forbidden in verified methods.');
        }
        $this->requireInliner($expr);

        if ($this->statelessThis !== null && $expr->var instanceof Variable && $expr->var->name === 'this') {
            return $this->inline($expr, $this->statelessThis, $expr->name->toString(), null, false, $env, $pc, $tail, $this->statelessThis);
        }

        $receiver = $this->forCall(fn (): Term => $this->translate($expr->var, $env, $pc));
        $className = match (true) {
            $receiver->sort->enum !== null => $receiver->sort->enum->className,
            $receiver->sort->record?->opaque !== null => throw $this->reject($expr, $receiver->sort->record->opaque),
            $receiver->sort->record?->objectShape === true => throw $this->reject($expr, sprintf('Method calls are not supported on an object shape (%s): its class is not known, so the method that runs is not either. Read its properties, or declare a readonly data class.', $receiver->sort->describe())),
            $receiver->sort->record !== null => $receiver->sort->record->className,
            $receiver->sort->isNullable() => throw $this->reject($expr, sprintf('$%s may be null here; check it first.', $this->describeSubject($expr->var))),
            default => throw $this->reject($expr, sprintf('Method calls are only supported on enums and data classes, not on a %s.', $receiver->sort->describe())),
        };

        return $this->inline($expr, $className, $expr->name->toString(), $this->encoding->define('recv', $receiver), false, $env, $pc, $tail);
    }

    /**
     * @param array<string, Term> $env
     * @param bool $tail whether the call is in tail position, the only place where it may throw
     */
    private function inline(Expr\MethodCall|StaticCall $call, string $className, string $method, ?Term $receiver, bool $lateStatic, array $env, Term $pc, bool $tail, ?string $statelessThis = null): Term
    {
        $inliner = $this->requireInliner($call);
        if ($call->isFirstClassCallable()) {
            throw $this->reject($call, 'First-class callable syntax is not supported.');
        }

        return $this->forCall(fn (): Term => $inliner->inline(
            $this,
            $this->classes->declaringClass(),
            $call,
            $this->lineOf($call),
            $className,
            $method,
            $receiver,
            $lateStatic,
            $call->args,
            $env,
            $pc,
            $tail,
            $statelessThis,
        ));
    }

    /**
     * Translates what a call reads from here, see {@see self::$inCall}.
     *
     * @param \Closure(): Term $translate
     */
    private function forCall(\Closure $translate): Term
    {
        $outer = $this->inCall;
        $this->inCall = true;
        try {
            return $translate();
        } finally {
            $this->inCall = $outer;
        }
    }

    private function requireInliner(Expr $call): MethodInliner
    {
        return $this->inliner ?? throw $this->reject($call, 'Method calls and instantiations are not part of the verified subset yet: side effects cannot be ruled out.');
    }

    /**
     * @param array<string, Term> $env
     */
    private function propertyFetch(PropertyFetch $expr, array $env, Term $pc): Term
    {
        if (!$expr->name instanceof Identifier) {
            throw $this->reject($expr, 'Dynamic property access ($obj->$prop) is forbidden in verified methods.');
        }

        $path = $this->pathOf($expr);
        if ($path !== null && isset($env[$path])) {
            return $env[$path];
        }

        $object = $this->translate($expr->var, $env, $pc);
        $property = $expr->name->toString();

        if ($object->sort->enum !== null) {
            return $this->enumProperty($expr, $object, $property);
        }

        if ($object->sort->kind === SortKind::Record && $object->sort->record !== null) {
            if ($object->sort->record->opaque !== null) {
                throw $this->reject($expr, $object->sort->record->opaque);
            }
            if (!isset($object->sort->record->fields[$property])) {
                throw $this->reject($expr, $object->sort->record->unmodelled[$property]
                    ?? ($object->sort->record->objectShape
                        ? sprintf('The object shape of $%s has no property $%s: declare it in the object{...} type, or PHP raises the warning "Undefined property" and yields null.', $this->describeSubject($expr->var), $property)
                        : sprintf('%s has no property $%s.', $object->sort->record->shortName(), $property)));
            }
            $this->rejectShadowedProperty($expr, $object->sort->record->className, $property, '->');
            $this->encoding->noteFieldRead($object->sort->smt, $property);

            return Smt::field($object, $property);
        }

        if ($object->sort->isNullable()) {
            throw $this->reject($expr, sprintf('$%s may be null here; check it first or use ?->.', $this->describeSubject($expr->var)));
        }
        if ($object->sort->isShape()) {
            throw $this->reject($expr, sprintf('An array shape is read with [\'%1$s\'], not ->%1$s.', $property));
        }

        if ($object->sort->isUnion()) {
            $classes = array_values(array_filter(array_map(
                static fn (UnionMember $member): ?string => $member->hasPayload() ? self::shortClassName($member->sort) : null,
                $object->sort->union->members ?? [],
            )));
            if ($classes !== []) {
                $subject = $this->pathOf($expr->var);

                throw $this->reject($expr, sprintf(
                    'Property access ->%s is not supported on a %s: check its class first, such as with %s instanceof %s.',
                    $property,
                    $object->sort->describe(),
                    $subject === null ? '$value' : '$' . $subject,
                    $classes[0],
                ));
            }
        }

        throw $this->reject($expr, sprintf('Property access ->%s is not supported on a %s.', $property, $object->sort->describe()));
    }

    private static function shortClassName(Sort $sort): ?string
    {
        return $sort->record?->shortName() ?? $sort->enum?->shortName();
    }

    /**
     * `$c->x` from a class S reads the private S::$x when $c is an instance of a subclass
     * of S, even if the subclass declares a public $x: PHP flags a property that redeclares
     * a private one, and then picks the private property of the calling scope
     * (zend_get_parent_private_property). The record models the subclass's property.
     */
    private function rejectShadowedProperty(PropertyFetch|NullsafePropertyFetch $expr, string $className, string $property, string $operator): void
    {
        $scope = $this->classes->declaringClass();
        if ($scope !== null && str_starts_with($className, 'object{')) {
            // The object can be of any class, including the calling class, whose private or protected property PHP would read.
            for ($class = $scope->getNativeReflection(); $class !== false; $class = $class->getParentClass()) {
                if ($class->hasProperty($property) && !$class->getProperty($property)->isPublic()) {
                    throw $this->reject($expr, sprintf('$%s%s%s is not supported here: %s has a property $%s that is not public, and PHP reads it instead when the object is an instance of %s. Rename the property, or read the object from a class without it.', $this->describeSubject($expr->var), $operator, $property, $class->getName(), $property, $class->getName()));
                }
            }

            return;
        }
        if ($scope === null || $scope->getName() === $className || !$this->lookups->hasClass($className)) {
            return;
        }
        $class = $this->lookups->getClass($className);
        $native = $scope->getNativeReflection();
        if (!$class->isSubclassOfClass($scope) || !$native->hasProperty($property)) {
            return;
        }

        $declared = $native->getProperty($property);
        if (!$declared->isPrivate() || $declared->getDeclaringClass()->getName() !== $scope->getName()) {
            return;
        }

        throw $this->reject($expr, sprintf(
            'From %1$s, $%2$s%3$s%4$s reads the private property %1$s::$%4$s, not %5$s::$%4$s: PHP picks the private property of the calling class. Rename one of the two properties.',
            $scope->getDisplayName(),
            $this->describeSubject($expr->var),
            $operator,
            $property,
            $class->getDisplayName(),
        ));
    }

    private function enumProperty(Expr $at, Term $object, string $property): Term
    {
        $enum = $object->sort->enum;
        if ($enum === null) {
            throw $this->reject($at, 'Not an enum.');
        }

        if ($property === 'name') {
            $this->encoding->requireEnumFunction($enum, 'name');

            return Smt::call($enum->nameFunction(), Sort::string(), $object);
        }

        if ($property === 'value' && $enum->backingType !== null) {
            try {
                $this->enums->evaluator()->enumUse($enum->className, $this->loaded);
            } catch (ConstantRefusal $refusal) {
                throw $this->reject($at, sprintf('->value of %s is not supported: %s', $enum->shortName(), $refusal->getMessage()));
            }
            $this->encoding->requireEnumFunction($enum, 'value');

            return Smt::call($enum->valueFunction(), $enum->backingType === 'int' ? Sort::int() : Sort::string(), $object);
        }

        throw $this->reject($at, match (true) {
            $property === 'value' && $enum->backed => sprintf('->value of %s is not supported: %s', $enum->shortName(), $enum->unmodelledBacking),
            $property === 'value' => sprintf('%s is not a backed enum, so it has no ->value.', $enum->shortName()),
            default => sprintf('Property ->%s is not available on enum %s.', $property, $enum->shortName()),
        });
    }

    /**
     * `$a?->b`: null when `$a` is null, else the field.
     *
     * @param array<string, Term> $env
     */
    private function nullsafePropertyFetch(NullsafePropertyFetch $expr, array $env, Term $pc): Term
    {
        if (!$expr->name instanceof Identifier) {
            throw $this->reject($expr, 'Dynamic property access ($obj?->$prop) is forbidden in verified methods.');
        }

        $object = $this->translate($expr->var, $env, $pc);
        $property = $expr->name->toString();

        if ($object->sort->isNull()) {
            return Smt::nullLiteral();
        }

        $nullable = $object->sort->isNullable();
        $record = $nullable ? $object->sort->inner : $object->sort;
        $unmodelled = $record?->record->opaque ?? $record?->record?->unmodelled[$property] ?? null;
        if ($unmodelled !== null) {
            throw $this->reject($expr, $unmodelled);
        }
        if ($record === null || $record->kind !== SortKind::Record || $record->record === null || !isset($record->record->fields[$property])) {
            throw $this->reject($expr, sprintf('Property access ?->%s is not supported on a %s.', $property, $object->sort->describe()));
        }
        $this->rejectShadowedProperty($expr, $record->record->className, $property, '?->');
        $this->encoding->noteFieldRead($record->smt, $property);

        $object = $this->encoding->define('o', $object);
        $field = Smt::field($nullable ? Smt::unwrap($object) : $object, $property);
        if (!$nullable) {
            return $field;
        }

        $fieldSort = $field->sort->isNullable() ? $field->sort : Sort::nullable($field->sort);
        $this->encoding->registerSort($fieldSort);

        return Smt::ite(Smt::isNone($object), Smt::none($fieldSort), $this->coerce($expr, $field, $fieldSort));
    }

    /**
     * `new Data(...)` for a data class whose constructor only promotes its properties.
     *
     * @param array<string, Term> $env
     */
    private function construct(New_ $expr, array $env, Term $pc): Term
    {
        if (!$expr->class instanceof Name) {
            throw $this->reject($expr, 'Dynamic instantiation is forbidden in verified methods.');
        }

        $className = $this->classes->resolve($expr->class, $this->lineOf($expr));
        $spec = $this->types->mapClass($className, $this->lineOf($expr));
        $record = $spec->sort->record;

        if ($record === null) {
            throw $this->reject($expr, sprintf('Cannot instantiate %s: only readonly data classes can be constructed.', $className));
        }
        if ($record->constructorOrder === null) {
            throw $this->reject($expr, sprintf('Cannot instantiate %s: %s.', $record->shortName(), $record->constructionRefusal));
        }
        $refusal = $this->types->constructorBodyRefusal($record->className);
        if ($refusal !== null) {
            throw $this->reject($expr, sprintf('Cannot instantiate %s: %s.', $record->shortName(), $refusal));
        }

        $class = $this->lookups->getClass($record->className);
        $constructor = $class->getConstructor();
        // PHPStan reports an inaccessible constructor too, but a proof must not rest on code that throws.
        if (!$this->canAccess($constructor->getDeclaringClass(), $constructor->isPrivate(), $constructor->isPublic())) {
            throw $this->reject($expr, sprintf('Cannot instantiate %s: its constructor is not accessible here.', $record->shortName()));
        }
        if (DeprecatedAttribute::amongReflected($constructor->getAttributes())) {
            throw $this->reject($expr, sprintf(
                'Cannot instantiate %s: its constructor is #[\Deprecated], and calling it triggers E_USER_DEPRECATED, which runs the error handler.',
                $record->shortName(),
            ));
        }
        // The object built here is destroyed at the end of the statement, or later.
        if ($class->hasNativeMethod('__destruct')) {
            throw $this->reject($expr, sprintf('Cannot instantiate %s: its destructor runs code that is not verified.', $record->shortName()));
        }
        try {
            $this->enums->evaluator()->instantiation($record->className, $this->loaded);
        } catch (ConstantRefusal $refusal) {
            throw $this->reject($expr, $refusal->escalated
                ? sprintf('Cannot instantiate %s: %s', $record->shortName(), $refusal->getMessage())
                : sprintf(
                    'Cannot instantiate %s: PHP evaluates every constant and property default of %s, its parents, interfaces and traits when it creates an object, and %s',
                    $record->shortName(),
                    $class->getDisplayName(),
                    $refusal->getMessage(),
                ));
        }

        $values = [];
        foreach ($expr->args as $position => $argument) {
            if (!$argument instanceof Arg || $argument->unpack) {
                throw $this->reject($expr, 'Argument unpacking is not supported.');
            }

            $field = $argument->name !== null ? $argument->name->toString() : ($record->constructorOrder[$position] ?? null);
            if ($field === null || !isset($record->fields[$field]) || isset($values[$field])) {
                throw $this->reject($expr, sprintf('Invalid argument for the constructor of %s.', $record->shortName()));
            }

            $values[$field] = $this->coerce(
                $argument->value,
                $this->translate($argument->value, $env, $pc),
                $record->fields[$field],
            );
        }

        if (count($values) !== count($record->fields)) {
            throw $this->reject($expr, sprintf('Every constructor argument of %s must be passed explicitly.', $record->shortName()));
        }

        $this->encoding->registerSort($spec->sort);

        return $this->encoding->define('obj', Smt::construct(
            $spec->sort,
            array_map(static fn (string $field): Term => $values[$field], array_keys($record->fields)),
        ));
    }

    /**
     * PHP reads the whole operand of `??` and `isset()` without a warning, so a list
     * element in the middle of the chain (`$lines[$i]['net'] ?? 0`) is quietly missing
     * rather than a read of a missing key. Only the last link is modelled.
     *
     * @param array<string, Term> $env
     */
    private function rejectQuietListChain(Expr $operand, array $env, Term $pc, string $construct): void
    {
        $node = $operand instanceof Expr\ArrayDimFetch || $operand instanceof PropertyFetch || $operand instanceof NullsafePropertyFetch
            ? $operand->var
            : null;
        while ($node instanceof Expr\ArrayDimFetch || $node instanceof PropertyFetch || $node instanceof NullsafePropertyFetch) {
            $through = $node instanceof Expr\ArrayDimFetch && $node->dim !== null ? $this->translate($node->var, $env, $pc)->sort : null;
            if ($through !== null && ($through->isList() || $through->isMap())) {
                throw $this->reject($operand, sprintf(
                    '%s on `%s` reads through the %s element `%s`, which is not modelled: PHP treats a missing element in the middle of the chain as unset. Check `isset(%s)` first, or read `%s` into a variable.',
                    $construct,
                    $this->printer->prettyPrintExpr($operand),
                    $through->isList() ? 'list' : 'array',
                    $this->printer->prettyPrintExpr($node),
                    $this->printer->prettyPrintExpr($node),
                    $this->printer->prettyPrintExpr($node),
                ));
            }
            $node = $node->var;
        }
    }
    /**
     * @param array<string, Term> $env
     */
    private function issetExpression(Isset_ $expr, array $env, Term $pc): Term
    {
        $checks = [];
        foreach ($expr->vars as $variable) {
            $this->rejectQuietListChain($variable, $env, $pc, 'isset()');
            $read = $variable instanceof Expr\ArrayDimFetch && $variable->dim !== null ? $variable : null;
            if ($read !== null) {
                $base = $this->keyedBase($read, $this->translate($read->var, $env, $pc));
                if ($base->sort->isList() || $base->sort->isMap()) {
                    $checks[] = $this->elementPresence($read, $base, $env, $pc)[0];
                    continue;
                }
                $term = $this->arrayDimFetch($read, $env, $pc, $base);
            } else {
                $term = $this->translate($variable, $env, $pc);
            }
            $checks[] = $term->sort->isNullable() ? Smt::not(Smt::isNone($term)) : Smt::bool(!$term->sort->isNull());
        }

        return Smt::all(...$checks);
    }

    /**
     * @param array<string, Term> $env
     */
    private function castToInt(Cast\Int_ $expr, array $env, Term $pc): Term
    {
        return $this->roundedQuotient($expr, $env, $pc)
            ?? $this->castOperandToInt($expr, $this->translate($expr->expr, $env, $pc), $pc);
    }

    /**
     * `(int) ceil($a / $b)`, `(int) floor($a / $b)` and `(int) ($a / $b)`, or null for any other cast.
     *
     * On two ints, `/` gives an int when the division is exact and the nearest float otherwise. With both operands
     * within 2^53, they are converted without loss, and the nearest float of an inexact quotient is on the same side of
     * every integer as the quotient: it is at least 1 / |$b| away from it, and rounding moves it by at most
     * |$a / $b| / 2^53. The three expressions are then the exact quotient rounded up, down and toward zero. An
     * obligation says that the operands are within 2^53; beyond, PHP can give a neighbour of the exact value.
     *
     * @param array<string, Term> $env
     */
    private function roundedQuotient(Cast\Int_ $expr, array $env, Term $pc): ?Term
    {
        $division = $expr->expr;
        $rounding = null;
        if (
            $division instanceof FuncCall && $division->name instanceof Name && !$division->isFirstClassCallable()
            && count($division->args) === 1 && $division->args[0] instanceof Arg && !$division->args[0]->unpack && $division->args[0]->name === null
        ) {
            $rounding = GlobalNames::globalFunction($this->lookups, $this->classes->namespace(), $division->name);
            if ($rounding !== 'ceil' && $rounding !== 'floor') {
                return null;
            }
            $division = $division->args[0]->value;
        }
        if (!$division instanceof BinaryOp\Div) {
            return null;
        }

        $left = $this->translate($division->left, $env, $pc);
        $right = $this->translate($division->right, $env, $pc);
        if (!$left->sort->isInt() || !$right->sort->isInt()) {
            $quotient = $this->division($division, $left, $right, $pc);
            if ($rounding !== null) {
                $quotient = $this->encoding->define('f', Smt::fpRound($rounding === 'ceil' ? 'RTP' : 'RTN', $this->toFloat($division, $quotient, $rounding . '() of a string')));
            }

            return $this->castOperandToInt($expr, $quotient, $pc);
        }

        $this->requireNonZero($division, $right, $pc);
        $this->obligate(ObligationKind::InexactQuotient, $expr, $pc, Smt::all(
            Smt::inRange($left, -self::EXACT_FLOAT_INT, self::EXACT_FLOAT_INT),
            Smt::inRange($right, -self::EXACT_FLOAT_INT, self::EXACT_FLOAT_INT),
        ));
        if (!$this->isConstant($right)) {
            $this->encoding->noteNonLinear('division', $this->printer->prettyPrintExpr($expr));
        }
        $function = match ($rounding) {
            'ceil' => 'php_ceildiv',
            'floor' => 'php_floordiv',
            null => 'php_intdiv',
        };

        return $this->encoding->define('i', Smt::call($function, Sort::int(), $left, $right));
    }

    private function castOperandToInt(Cast\Int_ $expr, Term $operand, Term $pc): Term
    {
        if ($operand->sort->isInt()) {
            return $operand;
        }
        if ($this->unionHolds($operand, ['int', 'float'])) {
            return $this->lift([$operand], $pc, fn (array $members, Term $memberPc): Term => $this->castOperandToInt($expr, $members[0], $memberPc));
        }
        if ($operand->sort->isString()) {
            throw $this->reject($expr, $this->stringToNumber('(int) of a string'));
        }
        if (!$operand->sort->isFloat()) {
            throw $this->reject($expr, ($operand->sort->isNullable() && $operand->sort->inner !== null ? $operand->sort->inner : $operand->sort)->isUnion()
                ? sprintf('(int) of a value of type %s is not supported: %s', $operand->sort->describe(), $this->unionRefusal($operand->sort, $expr->expr, ['int', 'float']))
                : sprintf('(int) of a %s is not supported: only int and float operands are.', $operand->sort->describe()));
        }

        $operand = $this->encoding->define('f', $operand);
        $this->obligate(ObligationKind::InvalidCast, $expr, $pc, Smt::all(
            Smt::fpCompare('fp.geq', $operand, Smt::floatLiteral(-9223372036854775808.0)),
            Smt::fpCompare('fp.lt', $operand, Smt::floatLiteral(9223372036854775808.0)),
        ));

        return $this->encoding->define('i', Smt::floatToInt($operand));
    }

    /**
     * @param array<string, Term> $env
     */
    private function castToFloat(Cast\Double $expr, array $env, Term $pc): Term
    {
        return $this->toFloat($expr->expr, $this->translate($expr->expr, $env, $pc), '(float) of a string');
    }

    /**
     * @param array<string, Term> $env
     * @return array<string, Term>
     */
    private function markNonNull(Expr $subject, array $env): array
    {
        if ($subject instanceof NullsafePropertyFetch) {
            // `$t?->x` is not null only when `$t` is not null and `$t->x` is not null.
            $env = $this->markNonNull($subject->var, $env);

            return $this->markNonNull(new PropertyFetch(self::withoutNullsafe($subject->var), $subject->name, $subject->getAttributes()), $env);
        }

        $path = $this->pathOf($subject);
        $current = $path === null ? null : $this->viewOf($subject, $path, $env);
        if ($path === null || $current === null || !$current->sort->isNullable()) {
            return $env;
        }

        $env[$path] = $this->encoding->define('nn', Smt::unwrap($current));

        return $env;
    }

    /**
     * The same chain of property reads with `?->` written `->`, once every object of the chain is known not to be null.
     */
    private static function withoutNullsafe(Expr $expr): Expr
    {
        return match (true) {
            $expr instanceof NullsafePropertyFetch => new PropertyFetch(self::withoutNullsafe($expr->var), $expr->name, $expr->getAttributes()),
            $expr instanceof PropertyFetch => new PropertyFetch(self::withoutNullsafe($expr->var), $expr->name, $expr->getAttributes()),
            default => $expr,
        };
    }

    /**
     * The term a variable or a property chain currently has: its narrowed view, its value, or the
     * property read, none when the subject cannot be read.
     *
     * @param array<string, Term> $env
     */
    private function viewOf(Expr $subject, string $path, array $env): ?Term
    {
        $current = $env[$path] ?? null;
        if ($current === null && $subject instanceof PropertyFetch) {
            try {
                return $this->translate($subject, $env, Smt::bool(true));
            } catch (VerificationRejected) {
                return null;
            }
        }

        return $current;
    }

    /**
     * What `is_int($x)`, `is_float()`, `is_string()`, `is_bool()`, `$x === false` and `$x === true` tell about
     * a union (or a nullable) when `$holds`, or when they do not hold: the view of `$x` keeps the members that
     * can still be the value. One member left is its payload, several are a smaller union, and a nullable that
     * can still be null stays nullable. A condition that no member can satisfy (or all members always satisfy)
     * leaves the view alone: the path it guards is dead, and nothing is assumed about it.
     *
     * @param 'int'|'float'|'string'|'bool'|'false'|'true'|'instance' $kind
     * @param array<string, Term> $env
     * @param array<int, bool> $instances for `instance`, whether each member by its position in the view is a C
     * @return array<string, Term>
     */
    private function narrowMembers(Expr $subject, string $kind, bool $holds, array $env, array $instances = []): array
    {
        $path = $this->pathOf($subject);
        $current = $path === null ? null : $this->viewOf($subject, $path, $env);
        if ($path === null || $current === null) {
            return $env;
        }

        $inner = $current->sort->isNullable() ? $current->sort->inner : null;
        $nullable = $inner !== null;
        $plain = $inner ?? $current->sort;

        if (!$plain->isUnion() || $plain->union === null) {
            // `is_int($x)` on `?int` is true only for a value that is not null.
            if ($holds && $nullable && ($kind === 'instance' ? ($instances[0] ?? false) : Smt::sortHasType($plain, $kind))) {
                $env[$path] = $this->encoding->define('nn', Smt::unwrap($current));
            }

            return $env;
        }

        $literal = $kind === 'true' || $kind === 'false';
        $maybe = static fn (UnionMember $member, int $position): bool => match ($kind) {
            'instance' => $instances[$position] ?? false,
            'int' => $member->sort->isInt(),
            'float' => $member->sort->isFloat(),
            'string' => $member->sort->isString(),
            'bool' => $member->sort->isBool(),
            'true' => $member->literal === true || ($member->literal === null && $member->sort->isBool()),
            'false' => $member->literal === false || ($member->literal === null && $member->sort->isBool()),
        };
        // `=== false` is certainly true of the literal `false` member, but only possibly of a `bool` member.
        $certain = static fn (UnionMember $member, int $position): bool => $literal ? $member->literal === ($kind === 'true') : $maybe($member, $position);

        $kept = [];
        foreach ($plain->union->members as $position => $member) {
            if ($holds ? $maybe($member, $position) : !$certain($member, $position)) {
                $kept[$position] = $member;
            }
        }
        $removesNull = $holds && $nullable;
        if ($kept === [] || (count($kept) === count($plain->union->members) && !$removesNull)) {
            return $env;
        }

        $value = $nullable ? Smt::unwrap($current) : $current;
        $pin = $holds && $literal ? $kind === 'true' : null;
        if (count($kept) === 1) {
            $member = reset($kept);
            $position = (int) array_key_first($kept);
            $view = match (true) {
                $member->literal !== null => Smt::bool($member->literal),
                $pin !== null => Smt::bool($pin),
                default => Smt::unionPayload($value, $position),
            };
        } elseif ($pin !== null) {
            return $env;
        } elseif (count($kept) === count($plain->union->members)) {
            $view = $value;
        } else {
            $view = Smt::restrictUnion($value, $kept);
            $this->encoding->registerSort($view->sort);
        }

        if ($nullable && !$holds) {
            // The null stays possible: a union of the kept members that is still nullable, which has no sort for the literal `false` or `true` alone.
            if ($view->atomic && ($view->isTrue() || $view->isFalse()) && $kept[array_key_first($kept)]->literal !== null) {
                return $env;
            }
            $wrapped = $this->some($view);
            $view = Smt::ite(Smt::isNone($current), Smt::none($wrapped->sort), $wrapped);
        }

        $env[$path] = $view->atomic ? $view : $this->encoding->define('nn', $view);

        return $env;
    }


    /**
     * What a message says to write for a union operand that is not narrowed.
     *
     * @param list<'int'|'float'|'string'|'bool'>|null $accepts the member types the operation takes; null lists them all
     */
    private function unionRefusal(Sort $sort, ?Node $at = null, ?array $accepts = null): string
    {
        $plain = $sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort;
        $path = $at instanceof Expr ? $this->pathOf($at) : null;
        $subject = $path === null ? '' : '$' . $path;
        $checks = [];
        foreach ($plain->union->members ?? [] as $member) {
            $check = match (true) {
                $member->literal !== null => null,
                $member->sort->isInt() && ($accepts === null || in_array('int', $accepts, true)) => 'is_int',
                $member->sort->isFloat() && ($accepts === null || in_array('float', $accepts, true)) => 'is_float',
                $member->sort->isString() && ($accepts === null || in_array('string', $accepts, true)) => 'is_string',
                $member->sort->isBool() && ($accepts === null || in_array('bool', $accepts, true)) => 'is_bool',
                default => null,
            };
            if ($check !== null) {
                $checks[] = $check . '(' . $subject . ')';
            }
        }
        if ($accepts !== null && !in_array('string', $accepts, true) && in_array('float', $accepts, true)) {
            foreach ($plain->union->members ?? [] as $member) {
                if ($member->hasPayload() && $member->sort->isString()) {
                    return 'its string member would be converted to a number, which is not supported: ' . self::STRING_TO_NUMBER;
                }
            }
        }
        if ($checks === []) {
            return self::UNION_REFUSAL;
        }
        $last = array_pop($checks);
        $list = $checks === [] ? $last : implode(', ', $checks) . ' or ' . $last;

        return sprintf('check its type first with %s; %s', $list, self::UNION_REFUSAL);
    }

    /**
     * The subject and the value of a comparison with the literal `true` or `false`.
     *
     * @return array{Expr, bool}|null
     */
    private function subjectComparedToBool(BinaryOp $comparison): ?array
    {
        $namespace = $this->classes->namespace();
        $literal = static function (Expr $e) use ($namespace): ?bool {
            if (!$e instanceof ConstFetch) {
                return null;
            }

            return match (GlobalNames::keyword($e->name, $namespace)) {
                'true' => true,
                'false' => false,
                default => null,
            };
        };

        $right = $literal($comparison->right);
        if ($right !== null) {
            return [$comparison->left, $right];
        }
        $left = $literal($comparison->left);

        return $left === null ? null : [$comparison->right, $left];
    }

    private function subjectComparedToNull(BinaryOp $comparison): ?Expr
    {
        $namespace = $this->classes->namespace();
        $isNull = static fn (Expr $e): bool => $e instanceof ConstFetch && GlobalNames::keyword($e->name, $namespace) === 'null';

        return match (true) {
            $isNull($comparison->right) => $comparison->left,
            $isNull($comparison->left) => $comparison->right,
            default => null,
        };
    }

    /**
     * The environment key under which a variable or a property chain is narrowed.
     */
    private function pathOf(Expr $expr): ?string
    {
        if ($expr instanceof Variable && is_string($expr->name)) {
            return $expr->name;
        }

        if ($expr instanceof PropertyFetch && $expr->name instanceof Identifier) {
            $base = $this->pathOf($expr->var);

            return $base === null ? null : $base . '->' . $expr->name->toString();
        }

        return null;
    }

    private function describeSubject(Expr $expr): string
    {
        // The callers write the $ of a variable themselves.
        return $this->pathOf($expr) ?? (string) preg_replace('/^\$/', '', $this->printer->prettyPrintExpr($expr));
    }

    private function checked(Term $value, Expr $at, Term $pc): Term
    {
        $value = $this->encoding->define('t', $value);

        if (!$this->isContract || $this->inCall) {
            $this->obligate(ObligationKind::Overflow, $at, $pc, Smt::inRange($value, PHP_INT_MIN, PHP_INT_MAX));
        }

        return $value;
    }

    /**
     * Whether a term is an integer literal, so that a product or a division by it stays linear.
     */
    private function isConstant(Term $term): bool
    {
        return $term->atomic && preg_match('/^(\d+|\(- \d+\))$/', $term->smt) === 1;
    }

    private function requireNonZero(Expr $at, Term $divisor, Term $pc): void
    {
        $this->obligate(ObligationKind::DivisionByZero, $at, $pc, Smt::not(Smt::eq($divisor, Smt::int(0))));
    }

    private function obligate(ObligationKind $kind, Expr $at, Term $pc, Term $goal, ?string $allowedWhere = null, ?string $guard = null): void
    {
        $this->encoding->require(new Obligation(
            $kind,
            $this->lineOf($at),
            $this->printer->prettyPrintExpr($at),
            $pc,
            $goal,
            $this->calls,
            $allowedWhere,
            $guard,
        ));
    }

    private function requireInt(Node $at, Term $term, string $message = ''): Term
    {
        if (!$term->sort->isInt()) {
            throw $this->reject($at, $message !== '' ? $message : $this->expected('an int operand', $term, $at, ['int']));
        }

        return $term;
    }

    private function requireNumber(Node $at, Term $term, string $stringOperation = 'A string operand'): Term
    {
        if (!$term->sort->isNumeric() && !$this->unionHolds($term, ['int', 'float'])) {
            if ($term->sort->isString()) {
                throw $this->reject($at, $this->stringToNumber($stringOperation));
            }
            throw $this->reject($at, $this->expected('a number (int or float)', $term, $at, ['int', 'float']));
        }

        return $term;
    }

    private function requireFloat(Node $at, Term $term): Term
    {
        if (!$term->sort->isFloat()) {
            throw $this->reject($at, $this->expected('a float', $term, $at, ['float']));
        }

        return $term;
    }

    private function requireString(Node $at, Term $term): Term
    {
        if (!$term->sort->isString()) {
            throw $this->reject($at, $this->expected('a string', $term, $at, ['string']));
        }

        return $term;
    }

    /**
     * @param list<'int'|'float'|'string'|'bool'> $accepts the member types the operation takes
     */
    private function expected(string $wanted, Term $got, Node $at, array $accepts): string
    {
        if (($got->sort->isNullable() && $got->sort->inner !== null ? $got->sort->inner : $got->sort)->isUnion()) {
            return sprintf('Expected %s but got %s: %s', $wanted, $got->sort->describe(), $this->unionRefusal($got->sort, $at, $accepts));
        }
        $opaque = ($got->sort->isNullable() && $got->sort->inner !== null ? $got->sort->inner : $got->sort)->record?->opaque;
        if ($opaque !== null) {
            return sprintf('Expected %s but got %s: %s', $wanted, $got->sort->describe(), $opaque);
        }

        return $got->sort->isNullable()
            ? sprintf('Expected %s but got %s, which may be null here: check it first with `!== null`, `isset()` or `??`.', $wanted, $got->sort->describe())
            : sprintf('Expected %s but got %s.', $wanted, $got->sort->describe());
    }

    private function toFloat(Node $at, Term $term, string $stringOperation = '(float) of a string'): Term
    {
        $this->requireNumber($at, $term, $stringOperation);
        if ($term->sort->isUnion()) {
            return $this->lift([$term], Smt::bool(true), fn (array $members): Term => $this->toFloat($at, $members[0], $stringOperation));
        }

        return $term->sort->isFloat() ? $term : $this->encoding->define('f', Smt::intToFloat($term));
    }

    /**
     * A conversion of a string to a number is not modelled: what to write instead.
     */
    private function stringToNumber(string $operation): string
    {
        return $operation . ' is not supported: ' . self::STRING_TO_NUMBER;
    }

    /**
     * Whether the union holds only members of these kinds, each with a payload: an operation that takes them
     * can be applied member by member.
     *
     * @param list<'int'|'float'|'string'|'bool'> $accepts
     */
    private function unionHolds(Term $term, array $accepts): bool
    {
        if (!$term->sort->isUnion() || $term->sort->union === null) {
            return false;
        }
        foreach ($term->sort->union->members as $member) {
            $kind = match (true) {
                !$member->hasPayload() => null,
                $member->sort->isInt() => 'int',
                $member->sort->isFloat() => 'float',
                $member->sort->isString() => 'string',
                $member->sort->isBool() => 'bool',
                default => null,
            };
            if ($kind === null || !in_array($kind, $accepts, true)) {
                return false;
            }
        }

        return true;
    }

    private function numericOperand(Term $term): bool
    {
        return $term->sort->isNumeric() || $this->unionHolds($term, ['int', 'float']);
    }

    /**
     * An operation on union operands, applied member by member, as PHP promotes them.
     *
     * @param list<Term> $operands
     * @param callable(list<Term>, Term): Term $operation
     */
    private function lift(array $operands, Term $pc, callable $operation): Term
    {
        return (new UnionLift($this->encoding))->apply($operands, $pc, $operation);
    }

    /**
     * Mixed int and float operands are computed as floats, with the int converted first.
     *
     * @return array{Term, Term}
     */
    private function promote(Term $left, Term $right): array
    {
        return [
            $left->sort->isFloat() ? $left : $this->encoding->define('f', Smt::intToFloat($left)),
            $right->sort->isFloat() ? $right : $this->encoding->define('f', Smt::intToFloat($right)),
        ];
    }

    /**
     * `['net' => $net, 'vat' => $vat]`: an array shape. The value of each key is translated
     * in the order written, and the fields are laid out in the canonical order of the sort,
     * which is not observable through any construct accepted here.
     *
     * @param array<string, Term> $env
     */
    private function arrayLiteral(Expr\Array_ $expr, array $env, Term $pc): Term
    {
        $keyed = 0;
        $spreads = false;
        foreach ($expr->items as $item) {
            if ($item->byRef) {
                throw $this->reject($expr, 'References in array literals are not supported: list the values, such as [$a, $b].');
            }
            $spreads = $spreads || $item->unpack;
            if ($item->key !== null) {
                ++$keyed;
            }
        }
        if ($spreads) {
            if ($keyed > 0) {
                throw $this->reject($expr, 'A spread is only supported in a list literal without keys, such as [...$items, $x]: PHP keeps the string keys of a spread array, which this literal would mix with the keys written.');
            }

            return $this->spreadLiteral($expr, $env, $pc);
        }
        if ($keyed > 0 && $keyed < count($expr->items)) {
            throw $this->reject($expr, 'An array literal is either a list without keys, such as [1, 2], or a shape with string keys, such as [\'net\' => 1]; mixing the two is not supported.');
        }
        if ($keyed === 0) {
            return $this->listLiteral($expr, $env, $pc);
        }

        /** @var list<int|string> $keys */
        $keys = [];
        $ints = 0;
        foreach ($expr->items as $item) {
            $key = $item->key;
            $int = self::intKeyOf($key);
            if ($int !== null) {
                ++$ints;
                $label = (string) $int;
            } elseif ($key instanceof String_ && (string) (int) $key->value === $key->value) {
                throw $this->reject($expr, sprintf('The key \'%1$s\' is converted by PHP to the int key %1$s: write the int %1$s, or a key that is not a decimal number.', $key->value));
            } elseif ($key instanceof String_) {
                $int = null;
                $label = $key->value;
            } else {
                throw $this->reject($expr, 'The keys of an array literal must be string literals, such as [\'net\' => $net].');
            }
            if (in_array($int ?? $label, $keys, true)) {
                throw $this->reject($expr, sprintf('Key %s appears twice in this array literal; PHP keeps the last value. Write it once.', $int !== null ? $label : "'" . $label . "'"));
            }
            $keys[] = $int ?? $label;
        }
        if ($ints > 0 && $ints < count($keys)) {
            throw $this->reject($expr, 'An array literal with both int and string keys is not supported: declare array<string, V> or array<int, V>, and use keys of one type.');
        }
        if ($ints > 0) {
            /** @var list<int> $keys */
            return $this->intKeyedLiteral($expr, $keys, $env, $pc);
        }
        /** @var list<string> $keys */

        /** @var array<string, Term> $values */
        $values = [];
        foreach ($expr->items as $position => $item) {
            $value = $this->translate($item->value, $env, $pc);
            if ($value->sort->isNever()) {
                throw $this->reject($item->value, 'A value that always throws cannot be stored in an array literal; write a throw statement.');
            }
            $values[$keys[$position]] = $value;
        }

        $sorted = $values;
        uksort($sorted, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
        $sort = Sort::shape(ShapeSort::of(array_map(static fn (Term $value): Sort => $value->sort, $sorted)), $keys);
        $term = Smt::shape($sort, array_values($sorted));

        // A `null` value has no datatype of its own: the literal stays a pair of terms until
        // coerce() gives it the type that makes the value `?T`.
        if ($sort->containsNull()) {
            return $term;
        }

        $defined = $this->encoding->define('shape', $term);
        $this->encoding->markClosed($defined, $keys);

        return $defined;
    }

    /**
     * The value of an int literal key: `5` and `-5`.
     */
    private static function intKeyOf(?Expr $key): ?int
    {
        if ($key instanceof Int_) {
            return $key->value;
        }
        if ($key instanceof UnaryMinus && $key->expr instanceof Int_) {
            return -$key->expr->value;
        }

        return null;
    }

    /**
     * `[5 => 'a', -1 => 'b']`: an `array<int, V>` in the order written. PHP keeps the order of the literal and
     * the keys are distinct, which the caller checked.
     *
     * @param list<int> $keys
     * @param array<string, Term> $env
     */
    private function intKeyedLiteral(Expr\Array_ $expr, array $keys, array $env, Term $pc): Term
    {
        $values = [];
        foreach ($expr->items as $item) {
            $value = $this->translate($item->value, $env, $pc);
            if ($value->sort->isNever()) {
                throw $this->reject($item->value, 'A value that always throws cannot be stored in an array literal; write a throw statement.');
            }
            $values[] = $value;
        }

        $valueSort = $this->commonValueSort($expr, array_map(static fn (Term $value): Sort => $value->sort, $values), 'array');
        foreach ($values as $value) {
            if (!$this->canCoerceValue($value, $valueSort)) {
                throw $this->reject($expr, sprintf('Cannot use a %s where an array<int, %s> is expected.', $value->sort->describe(), $valueSort->describe()));
            }
        }

        $map = Sort::map(Sort::int(), $valueSort);
        $keyTerms = array_map(static fn (int $key): Term => Smt::int($key), $keys);
        $coerced = array_map(fn (Term $value): Term => $this->coerce($expr, $value, $valueSort), $values);
        $term = $this->encoding->define('map', Smt::mapLiteral($map, $keyTerms, $coerced, $this->encoding->freshLiteralBase($map)));
        foreach ($keyTerms as $key) {
            $this->encoding->registerKey($key);
        }

        return $term;
    }

    /**
     * `[...$a, $x, ...$b]`: PHP renumbers the keys of a spread list from 0, so the literal is
     * exactly the list of the elements in order, whatever the next free key of the lists
     * spread. Only lists can be spread: the keys of any other array are kept.
     *
     * @param array<string, Term> $env
     */
    private function spreadLiteral(Expr\Array_ $expr, array $env, Term $pc): Term
    {
        $segments = [];
        $element = null;
        foreach ($expr->items as $item) {
            $value = $this->translate($item->value, $env, $pc);
            if ($value->sort->isNever()) {
                throw $this->reject($item->value, 'A value that always throws cannot be stored in an array literal; write a throw statement.');
            }
            if ($item->unpack) {
                if ($value->sort->isList()) {
                    if ($element !== null && !$element->equals($value->sort->element ?? $element)) {
                        throw $this->reject($expr, sprintf('The lists spread here have different element types (%s and %s); a list must hold a single type.', $element->describe(), $value->sort->element?->describe() ?? '?'));
                    }
                    $element = $value->sort->element;
                } elseif (!$value->sort->isEmptyList()) {
                    throw $this->reject($item->value, sprintf(
                        'Only a list<T> can be spread in a list literal, not `%s` (%s): PHP keeps the keys of other arrays, which are not 0..n-1. Spread a list, or build the array with its keys.',
                        $this->printer->prettyPrintExpr($item->value),
                        $value->sort->describe(),
                    ));
                }
            } elseif ($value->sort->isList() || $value->sort->isEmptyList() || ($value->sort->isNullable() && $value->sort->inner?->isList() === true)) {
                throw $this->reject($expr, 'A list of lists is not supported yet: nested lists are not modelled. Use a list of data classes or of array shapes.');
            } elseif ($value->sort->containsNull() && !$value->sort->isNull()) {
                throw $this->reject($item->value, sprintf('A %s with a null value cannot be an element of a list: build it from values that have the type it will hold.', $value->sort->describe()));
            }
            $segments[] = [$value, $item->unpack];
        }
        if ($element === null) {
            throw $this->reject($expr, 'Spreading only [] gives no element type; spread a list<T>, such as [...$items, $x].');
        }

        $list = Sort::list($element);
        $this->encoding->registerSort($element);
        $result = $firstSpread = null;
        foreach ($segments as [$value, $spread]) {
            if ($spread) {
                if ($value->sort->isEmptyList()) {
                    continue;
                }
                if ($result === null) {
                    $result = $firstSpread = $value;
                } else {
                    $result = ListConcat::concat($this->encoding, $result, $value);
                }
                continue;
            }
            if (!$this->canCoerce($value->sort, $element)) {
                throw $this->reject($expr, sprintf(
                    'The elements of this list have different types (%s and %s); a list must hold a single type. Convert the elements first, such as (float) $x.',
                    $element->describe(),
                    $value->sort->describe(),
                ));
            }
            $single = $this->coerce($expr, $value, $element);
            $result = $this->encoding->define('list', $result === null
                ? Smt::listLiteral($list, [$single], $this->encoding->fresh('base', $list))
                : Smt::listAppend($result, $single));
        }

        if ($result === null) {
            throw new LogicException('A spread literal has at least one list.');
        }
        if ($result->smt === $firstSpread?->smt) {
            // `[...$a]` is a new array: it is not the value of `$a`, whose next free key may differ.
            $copy = $this->encoding->fresh('list', $list);
            $this->encoding->assert(Smt::eq($copy, $result));

            return $copy;
        }

        return $result;
    }
    /**
     * `[a, b]`, a list whose elements have one type (`null` makes it nullable), and `[]`, which
     * has no element type until it meets the one of a variable, a return type or the other
     * branch of a conditional.
     *
     * @param array<string, Term> $env
     */
    private function listLiteral(Expr\Array_ $expr, array $env, Term $pc): Term
    {
        if ($expr->items === []) {
            return Smt::symbol('empty_list', Sort::emptyList());
        }

        $values = [];
        foreach ($expr->items as $item) {
            $value = $this->translate($item->value, $env, $pc);
            if ($value->sort->isNever()) {
                throw $this->reject($item->value, 'A value that always throws cannot be stored in an array literal; write a throw statement.');
            }
            if ($value->sort->isList() || $value->sort->isEmptyList() || ($value->sort->isNullable() && $value->sort->inner?->isList() === true)) {
                throw $this->reject($expr, 'A list of lists is not supported yet: nested lists are not modelled. Use a list of data classes or of array shapes.');
            }
            if ($value->sort->containsNull() && !$value->sort->isNull()) {
                throw $this->reject($item->value, sprintf('A %s with a null value cannot be an element of a list: build it from values that have the type it will hold.', $value->sort->describe()));
            }
            $values[] = $value;
        }

        $bare = [];
        $nullable = false;
        foreach ($values as $value) {
            if ($value->sort->isNull()) {
                $nullable = true;
                continue;
            }
            $nullable = $nullable || $value->sort->isNullable();
            $bare[] = $value->sort->isNullable() && $value->sort->inner !== null ? $value->sort->inner : $value->sort;
        }
        if ($bare === []) {
            throw $this->reject($expr, 'A list holding only null has no element type; give the list a type by returning it, or use a value of the type it will hold.');
        }
        foreach ($bare as $sort) {
            if (!$sort->equals($bare[0])) {
                throw $this->reject($expr, sprintf(
                    'The elements of this list have different types (%s and %s); a list must hold a single type. Convert the elements first, such as (float) $x, or use an array shape with a key per value.',
                    $bare[0]->describe(),
                    $sort->describe(),
                ));
            }
        }

        $element = $nullable ? Sort::nullable($bare[0]) : $bare[0];
        $list = Sort::list($element);
        $base = $this->encoding->fresh('base', $list);
        $this->encoding->registerSort($element);

        $elements = array_map(fn (Term $value): Term => $this->coerce($expr, $value, $element), $values);
        $literal = $this->encoding->define('list', Smt::listLiteral($list, $elements, $base));
        $this->encoding->markLiteralList($literal, $elements);

        return $literal;
    }

    private function emptyListOf(Sort $list): Term
    {
        return $this->encoding->define('list', Smt::emptyListOf($list, $this->encoding->fresh('base', $list)));
    }

    /**
     * `$shape['net']`, with a string literal that is a key of the shape: the type requires
     * the key, so PHP raises no warning.
     *
     * @param array<string, Term> $env
     */
    private function arrayDimFetch(Expr\ArrayDimFetch $expr, array $env, Term $pc, ?Term $base = null): Term
    {
        if ($expr->dim === null) {
            throw $this->reject($expr, 'Cannot use [] for reading.');
        }

        $base ??= $this->translate($expr->var, $env, $pc);
        if ($base->sort->isEmptyList()) {
            throw $this->reject($expr, 'This list is always empty, so reading from it always reads a missing key; append to the list before reading it, or check count() first.');
        }
        if ($base->sort->isList()) {
            return $this->listRead($expr, $base, $env, $pc);
        }
        if ($base->sort->isMap()) {
            return $this->mapRead($expr, $base, $env, $pc);
        }

        $shape = $base->sort->shape;
        if (!$base->sort->isShape() || $shape === null) {
            throw $this->reject($expr, match (true) {
                $base->sort->isString() => 'Reading [...] is only supported on lists and array shapes, not on a string; string offsets are not supported, use str_starts_with() or strlen().',
                $base->sort->isNullable() && $base->sort->inner?->isMap() === true => sprintf('Reading [...] is only supported on an array that cannot be null, not on a %s, which may be null here: check it first with `!== null`.', $base->sort->describe()),
                $base->sort->isNullable() => sprintf('Reading [...] is only supported on lists and array shapes, not on a %s, which may be null here: check it first with `!== null`, `isset()` or `??`.', $base->sort->describe()),
                default => sprintf('Reading [...] is only supported on lists and array shapes, not on a %s.', $base->sort->describe()),
            });
        }
        if (!$expr->dim instanceof String_ && $this->encoding->closedOrder($base) !== null) {
            return $this->mapRead($expr, $this->closedToMap($expr, $base), $env, $pc);
        }
        if (!$expr->dim instanceof String_) {
            throw $this->reject($expr, 'The key of an array shape must be a string literal naming one of its keys, such as $totals[\'net\'].');
        }
        if (!$shape->has($expr->dim->value)) {
            $names = array_map(static fn (string $key): string => "'" . $key . "'", $shape->keys());
            $last = array_pop($names);

            throw $this->reject($expr, sprintf(
                "%s has no key '%s'; its keys are %s.",
                $base->sort->describe(),
                $expr->dim->value,
                $names === [] ? $last : implode(', ', $names) . ' and ' . $last,
            ));
        }

        return Smt::shapeField($base, $expr->dim->value);
    }

    /**
     * The array that a read through a key looks into: a shape that is exactly a literal, read with a key that is not
     * a string literal, is the map it is in PHP.
     */
    private function keyedBase(Expr\ArrayDimFetch $read, Term $base): Term
    {
        if ($base->sort->isShape() && !$read->dim instanceof String_ && $this->encoding->closedOrder($base) !== null) {
            return $this->closedToMap($read, $base);
        }

        return $base;
    }

    /**
     * `$list[$i]`. PHP warns and yields null when the key does not exist, and a warning runs
     * the error handler, so the read is allowed only where the key provably exists.
     *
     * @param array<string, Term> $env
     */
    private function listRead(Expr\ArrayDimFetch $expr, Term $list, array $env, Term $pc): Term
    {
        $index = $this->listIndex($expr, $env, $pc);
        $subject = $this->printer->prettyPrintExpr($expr->var);
        $position = $this->printer->prettyPrintExpr($expr->dim ?? $expr);
        $guard = match (true) {
            $expr->dim instanceof Int_ && $expr->dim->value >= 0 => sprintf('count(%s) > %s', $subject, $position),
            default => sprintf(
                '%1$s >= 0 && %1$s < count(%2$s)',
                $expr->dim instanceof Variable || $expr->dim instanceof Int_ || $expr->dim instanceof PropertyFetch || $expr->dim instanceof Expr\ArrayDimFetch ? $position : '(' . $position . ')',
                $subject,
            ),
        };

        $this->obligate(ObligationKind::UndefinedKey, $expr, $pc, Smt::hasKey($list, $index), guard: $guard);

        return $this->encoding->define('elem', Smt::listItem($list, $index));
    }

    /**
     * `$map[$key]`. PHP warns and yields null when the key does not exist, so the read is allowed only
     * where the key provably exists, like the read of a list.
     *
     * @param array<string, Term> $env
     */
    private function mapRead(Expr\ArrayDimFetch $expr, Term $map, array $env, Term $pc): Term
    {
        $key = $this->mapKey($expr, $map, $env, $pc);
        $guard = sprintf('array_key_exists(%s, %s)', $this->printer->prettyPrintExpr($expr->dim ?? $expr), $this->printer->prettyPrintExpr($expr->var));

        $this->obligate(ObligationKind::UndefinedKey, $expr, $pc, Smt::mapHasKey($map, $key), guard: $guard);

        return $this->encoding->define('elem', Smt::mapValue($map, $key));
    }

    /**
     * The key of a read of a map, which PHP would otherwise convert: only a value of the type of the keys is one.
     * A string key is the PHP key (an int key `n` is the string `(string) $n`, see {@see MapKeys}), so a read
     * with a string is exact whatever the caller put in the array.
     *
     * @param array<string, Term> $env
     */
    private function mapKey(Expr\ArrayDimFetch $read, Term $map, array $env, Term $pc): Term
    {
        $dim = $read->dim ?? throw $this->reject($read, 'Cannot use [] for reading.');

        return $this->mapKeyOf($dim, $map, $this->translate($dim, $env, $pc));
    }

    private function mapKeyOf(Node $at, Term $map, Term $key): Term
    {
        $wanted = $map->sort->key ?? throw new LogicException('A map has a key sort.');
        if (!$key->sort->equals($wanted)) {
            throw $this->reject($at, $this->wrongKey($map->sort, $wanted, $key->sort));
        }

        $key = $this->encoding->define('key', $key);
        $this->encoding->registerMap($map);
        $this->encoding->registerKey($key);

        return $key;
    }

    private function wrongKey(Sort $map, Sort $wanted, Sort $got): string
    {
        $name = $map->describe();
        $kind = $wanted->isString() ? 'a string' : 'an int';

        return match (true) {
            $got->isInt() && $wanted->isString() => sprintf("The key of an %s must be a string, not an int: PHP converts '1' to the key 1, so mixing int and string keys is not modelled.", $name),
            $got->isString() && $wanted->isInt() => sprintf("The key of an %s must be an int, not a string: PHP converts '1' to 1 but keeps '01', which is not modelled.", $name),
            $got->isFloat() => 'A float key is not supported: PHP truncates it to an int, with a deprecation for a fractional part.',
            $got->isBool() => 'A bool key is not supported: PHP converts true to 1 and false to 0; write 1 or 0.',
            $got->isNull() => "A null key is not supported: PHP uses '' for it, and PHP 8.5 deprecates it; write ''.",
            $got->isNullable() => sprintf('The key of an %s must be %s, not a %s, which may be null here: check it first with `!== null`.', $name, $kind, $got->describe()),
            $got->isUnion() => sprintf('The key of an %s must be %s, not a %s: check its type first, such as with %s.', $name, $kind, $got->describe(), $wanted->isString() ? 'is_string($key)' : 'is_int($key)'),
            default => sprintf('The key of an %s must be %s, not a %s.', $name, $kind, $got->describe()),
        };
    }

    /**
     * Whether coerce() can give a value of one sort the other sort: nothing to do, `null`
     * or a `T` for a `?T`, `[]` for a list, or an array shape whose fields can each be coerced.
     */
    public function canCoerce(Sort $from, Sort $to): bool
    {
        if ($from->equals($to)) {
            return true;
        }
        if ($from->isEmptyList()) {
            return $to->isList() || $to->isMap() || ($to->isNullable() && ($to->inner?->isList() === true || $to->inner?->isMap() === true));
        }
        if ($to->isNullable() && $to->inner !== null) {
            if ($from->isNullable() && $from->inner !== null) {
                return ($to->inner->isUnion() && $this->canCoerce($from->inner, $to->inner)) || $this->canWiden($from->inner, $to->inner);
            }

            return $from->isNull() || $from->equals($to->inner) || ($from->isShape() && $this->canCoerce($from, $to->inner)) || ($to->inner->isUnion() && $this->canCoerce($from, $to->inner)) || $this->canWiden($from, $to->inner);
        }
        if ($to->isUnion() && $to->union !== null) {
            if ($from->isUnion() && $from->union !== null) {
                foreach ($from->union->members as $member) {
                    if ($to->union->positionOf($member->sort, $member->literal) === null) {
                        return false;
                    }
                }

                return true;
            }

            return $to->union->positionOf($from) !== null;
        }
        if ($this->canWiden($from, $to)) {
            return true;
        }

        if ($from->isShape() && $to->isShape() && $from->shape !== null && $to->shape !== null) {
            if ($from->shape->keys() !== $to->shape->keys()) {
                return false;
            }
            foreach ($from->shape->fields as $key => $field) {
                if (!$this->canCoerce($field, $to->shape->fields[$key])) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Like {@see self::canCoerce()} for a value, which can be the literal `false` or `true`
     * of a union member that holds no payload (`int|false`): a bool that is not that literal
     * is not a member of the union, however PHPStan sees it.
     */
    public function canCoerceValue(Term $value, Sort $target): bool
    {
        if ($this->canCoerce($value->sort, $target)) {
            return true;
        }

        $plain = $target->isNullable() && $target->inner !== null ? $target->inner : $target;
        if ($value->sort->isShape() && $this->canConvertToMap($value, $plain)) {
            return true;
        }

        return $plain->union !== null
            && $value->sort->isBool()
            && ($value->isTrue() || $value->isFalse())
            && $plain->union->positionOf(Sort::bool(), $value->isTrue()) !== null;
    }

    /**
     * A value of one member of a union, or of a union with fewer members, as a value of the union:
     * the constructor of its member, and for a smaller union the constructor of each member it holds.
     */
    private function intoUnion(Term $term, Sort $union, bool $define = true): Term
    {
        $result = ContainerWidening::intoUnion($this->encoding, $term, $union);

        return $define && $term->sort->isUnion() ? $this->encoding->define('u', $result) : $result;
    }

    /**
     * The same array under a type that is wider field by field: PHP does not touch the value.
     */
    private function rebuildShape(Node $at, Term $term, Sort $target): Term
    {
        $from = $term->sort->shape;
        $to = $target->shape;
        if ($from === null || $to === null) {
            throw $this->reject($at, sprintf('Cannot use a %s where a %s is expected.', $term->sort->describe(), $target->describe()));
        }

        $parts = [];
        foreach ($from->keys() as $position => $key) {
            $part = $term->components[$position] ?? Smt::shapeField($term, $key);
            $parts[] = $this->coerce($at, $part, $to->fields[$key]);
        }

        $rebuilt = $this->encoding->define('shape', Smt::shape($target, $parts));
        $order = $this->encoding->closedOrder($term);
        if ($order !== null) {
            $this->encoding->markClosed($rebuilt, $order);
        }

        return $rebuilt;
    }

    /**
     * Whether a shape that is exactly a literal can be given the type of a map: its fields all fit the value type.
     */
    private function canConvertToMap(Term $shape, Sort $target): bool
    {
        $order = $this->encoding->closedOrder($shape);
        if ($order === null || !$target->isMap() || $target->key?->isString() !== true || $target->element === null) {
            return false;
        }
        foreach ($order as $key) {
            if (!$this->canCoerceValue(Smt::shapeField($shape, $key), $target->element)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An array shape that is exactly a literal, as the `array<string, V>` it is in PHP: the same keys in the same
     * order, with the value type `$valueSort`, or the one that all its values share (a union of their types when
     * they differ). A shape received from outside is never converted: it may hold other keys, in any order.
     */
    private function closedToMap(Node $at, Term $shape, ?Sort $valueSort = null): Term
    {
        $order = $this->encoding->closedOrder($shape) ?? throw new LogicException('Only a closed shape becomes a map.');
        $fields = [];
        foreach ($order as $key) {
            $fields[] = Smt::shapeField($shape, $key);
        }
        $valueSort ??= $this->commonValueSort($at, array_map(static fn (Term $field): Sort => $field->sort, $fields), 'array');
        foreach ($fields as $field) {
            if (!$this->canCoerceValue($field, $valueSort)) {
                throw $this->reject($at, sprintf('Cannot use a %s where an array<string, %s> is expected.', $shape->sort->describe(), $valueSort->describe()));
            }
        }

        $map = Sort::map(Sort::string(), $valueSort);
        $keys = array_map(static fn (string $key): Term => Smt::stringLiteral($key), $order);
        $values = array_map(fn (Term $field): Term => $this->coerce($at, $field, $valueSort), $fields);
        $term = $this->encoding->define('map', Smt::mapLiteral($map, $keys, $values, $this->encoding->freshLiteralBase($map)));
        foreach ($keys as $key) {
            $this->encoding->registerKey($key);
        }

        return $term;
    }

    /**
     * `[]` as an `array<K, V>`.
     */
    private function emptyMapOf(Sort $map): Term
    {
        return $this->encoding->define('map', Smt::emptyMapOf($map, $this->encoding->freshLiteralBase($map)));
    }

    /**
     * What to write when a list is used where an `array<int, V>` is declared: the two are different types for this
     * extension, because a list is exactly the keys 0..n-1 in order and an `array<int, V>` has any int keys.
     */
    public function listForMapHint(Sort $from, Sort $to): string
    {
        if (!$from->isList() || !$to->isMap() || $to->key?->isInt() !== true) {
            return '';
        }

        return sprintf(' A list and an array<int, V> are modelled as different types: declare list<V> (here %s) instead of array<int, V>.', $from->describe());
    }

    /**
     * Whether a list or map of one sort can be given the sort of another whose elements or values are wider: the
     * same keys, and each element a member of a union that holds its sort, or a `T` for a `?T`. A shape or a list
     * as an element is not widened: rebuilding it needs a definition, which cannot sit under the quantifier of
     * {@see ContainerWidening}.
     */
    private function canWiden(Sort $from, Sort $to): bool
    {
        if ($from->kind !== $to->kind || $from->element === null || $to->element === null || $from->equals($to)) {
            return false;
        }
        if ($from->isMap() && $from->key?->equals($to->key ?? $from->element) !== true) {
            return false;
        }
        $source = $from->element;
        $plain = $source->isNullable() && $source->inner !== null ? $source->inner : $source;
        if ($plain->isShape() || $plain->isList() || $plain->isMap() || $plain->isNull() || $plain->isEmptyList()) {
            return false;
        }

        return !$source->equals($to->element) && $this->canCoerce($source, $to->element);
    }

    /**
     * A value of the element sort of a widened container as a value of the wider element sort. It is a term
     * over the value itself, with no definition, because it is also asserted under a quantifier.
     */
    private function inject(Term $value, Sort $target): Term
    {
        return ContainerWidening::inject($this->encoding, $value, $target);
    }

    /**
     * The same list or map under a wider type, as a nullable or not.
     */
    private function widenContainer(Term $term, Sort $target): Term
    {
        $plainTarget = $target->isNullable() && $target->inner !== null ? $target->inner : $target;
        $this->encoding->registerSort($target);
        $widen = fn (Term $source): Term => ContainerWidening::widen(
            $this->encoding,
            $source,
            $plainTarget,
            fn (Term $value): Term => $this->inject($value, $plainTarget->element ?? throw new LogicException('A container has an element sort.')),
        );
        if ($term->sort->isNullable()) {
            $nullable = $this->encoding->define('c', $term);

            return Smt::ite(Smt::isNone($nullable), $this->none($target), $this->some($widen(Smt::unwrap($nullable))));
        }

        return $target->isNullable() ? $this->some($widen($term)) : $widen($term);
    }

    /**
     * The value type of an array that holds values of these types: the type they share, or the union of their types
     * when they differ and each is an int, a float, a string, a bool, an enum or a data class.
     *
     * @param list<Sort> $sorts
     */
    private function commonValueSort(Node $at, array $sorts, string $what): Sort
    {
        $bare = [];
        $nullable = false;
        foreach ($sorts as $sort) {
            if ($sort->isNull()) {
                $nullable = true;
                continue;
            }
            $plain = $sort->isNullable() && $sort->inner !== null ? $sort->inner : $sort;
            if ($plain->isList() || $plain->isMap() || $plain->isEmptyList()) {
                throw $this->reject($at, sprintf('An %s holding arrays is not supported yet: an array of arrays is not modelled. Use an array of data classes or of array shapes.', $what));
            }
            if ($sort->containsNull()) {
                throw $this->reject($at, sprintf('A %s with a null value cannot be a value of an %s: build it from values that have the type it will hold.', $sort->describe(), $what));
            }
            $nullable = $nullable || $sort->isNullable();
            $bare[$plain->smt] = $plain;
        }
        if ($bare === []) {
            throw $this->reject($at, sprintf('An %s holding only null has no value type; give it a value of the type it will hold.', $what));
        }

        $bare = array_values($bare);
        if (count($bare) === 1) {
            return $nullable ? Sort::nullable($bare[0]) : $bare[0];
        }
        $members = [];
        foreach ($bare as $sort) {
            if (!in_array($sort->kind, [SortKind::Int, SortKind::Float, SortKind::String, SortKind::Bool, SortKind::Enum, SortKind::Record], true)) {
                throw $this->reject($at, sprintf(
                    'The values of this %s have different types (%s and %s), which one array type cannot hold: convert them to one type, or give the values a union of ints, floats, strings, bools, enums or data classes.',
                    $what,
                    $bare[0]->describe(),
                    $sort->describe(),
                ));
            }
            $members[] = new UnionMember($sort);
        }
        if ($nullable) {
            throw $this->reject($at, sprintf('The values of this %s have different types and some are null, which one array type cannot hold: give the values one type, or no null.', $what));
        }

        return Sort::union(UnionSort::of($members));
    }

    /**
     * `$array[$key] = $value` on an array built in the method: `[]` or an array literal that becomes a shape or a
     * map, or a map built by earlier writes. The result is a new array; the old one is untouched.
     *
     * - a string literal key on `[]` or on a literal shape: the shape with that field set, in place if the key is
     *   there and at the end if not (its type can change, as for PHPStan's array shapes);
     * - any other key: a map `array<K, V>` (a literal shape is converted first), written like PHP does.
     *
     * @param array<string, Term> $env
     */
    public function write(Expr $at, Expr\ArrayDimFetch $target, Term $array, Term $value, array $env, Term $pc): Term
    {
        $dim = $target->dim ?? throw new LogicException('A write has a key.');
        $closed = $this->encoding->closedOrder($array);
        if ($dim instanceof String_ && ($array->sort->isEmptyList() || $closed !== null)) {
            return $this->writeField($at, $dim, $array->sort->isEmptyList() ? null : $array, $closed ?? [], $value);
        }

        $key = $this->translate($dim, $env, $pc);
        $map = match (true) {
            $array->sort->isMap() => $array,
            $closed !== null => $this->closedToMap($at, $array),
            $array->sort->isEmptyList() => $this->emptyMapForKey($at, $dim, $key, $value),
            default => throw $this->reject($at, sprintf('Cannot write to a %s.', $array->sort->describe())),
        };

        return $this->put($at, $dim, $map, $key, $value, $pc);
    }

    /**
     * `$shape['key'] = $value` where `$shape` is `[]` or a literal.
     *
     * @param list<string> $order
     */
    private function writeField(Expr $at, String_ $dim, ?Term $shape, array $order, Term $value): Term
    {
        if ((string) (int) $dim->value === $dim->value) {
            throw $this->reject($at, sprintf('The key \'%1$s\' is converted by PHP to the int key %1$s: write the int %1$s, or a key that is not a decimal number.', $dim->value));
        }
        $fields = [];
        foreach ($order as $key) {
            $fields[$key] = Smt::shapeField($shape ?? throw new LogicException('A field of a shape needs the shape.'), $key);
        }
        $fields[$dim->value] = $value;
        $written = array_map(strval(...), array_keys($fields));
        uksort($fields, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
        $sort = Sort::shape(ShapeSort::of(array_map(static fn (Term $field): Sort => $field->sort, $fields)), $written);
        if ($sort->containsNull()) {
            throw $this->reject($at, sprintf('A value of type %s cannot be written into an array built in the method: it has no type of its own. Write a value of the type the array will hold.', $value->sort->describe()));
        }
        $term = $this->encoding->define('shape', Smt::shape($sort, array_values($fields)));
        $this->encoding->markClosed($term, $written);

        return $term;
    }

    /**
     * The map `[]` becomes when its first key is written: `array<int, V>` or `array<string, V>` after the key and the value.
     */
    private function emptyMapForKey(Expr $at, Expr $dim, Term $key, Term $value): Term
    {
        $valueSort = $this->commonValueSort($at, [$value->sort], 'array');
        if (!$key->sort->isInt() && !$key->sort->isString()) {
            throw $this->reject($dim, $this->wrongKey(Sort::map(Sort::string(), $valueSort), Sort::string(), $key->sort));
        }

        return $this->emptyMapOf(Sort::map($key->sort, $valueSort));
    }

    /**
     * `$map[$key] = $value` on a map: a key that is there keeps its position and takes the value, a new key goes at the
     * end. A string key that PHP would convert to an int key is not a string key any more, so the write carries the
     * obligation that it is not one (a literal key is checked here).
     */
    private function put(Expr $at, Expr $dim, Term $map, Term $key, Term $value, Term $pc): Term
    {
        $map = $this->encoding->define('map', $map);
        if ($dim instanceof String_ && $map->sort->key?->isString() === true && (string) (int) $dim->value === $dim->value) {
            throw $this->reject($at, sprintf('The key \'%1$s\' is converted by PHP to the int key %1$s, so the array would not have only string keys: write a key that is not a decimal number.', $dim->value));
        }
        $key = $this->mapKeyOf($dim, $map, $key);

        $valueSort = $map->sort->element ?? throw new LogicException('A map has a value sort.');
        if (!$this->canCoerceValue($value, $valueSort)) {
            throw $this->reject($at, sprintf(
                'Writing a %s into an %s would make an array of values of different types, which is not modelled for an array built by writes: declare the values with one type, such as array<string, float|string> for the result and write every value the same way, or convert the value first, such as (float) $x.',
                $value->sort->describe(),
                $map->sort->describe(),
            ));
        }
        $stored = $this->encoding->define('value', $this->coerce($at, $value, $valueSort));

        if ($map->sort->key?->isString() === true && !$dim instanceof String_) {
            $this->obligate(ObligationKind::IntKey, $at, $pc, Smt::not(Smt::isIntLike($key)));
        }

        return $this->encoding->define('map', Smt::mapPut($map, $key, $stored));
    }

    private function shapeIdentityRefusal(): string
    {
        return 'Array shapes compared with === also compare the order of their keys and any extra keys, which the type array{...} does not fix; compare the elements instead, such as $a[\'net\'] === $b[\'net\'].';
    }

    /**
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     */
    private function count(FuncCall $call, array $arguments, array $env, Term $pc): Term
    {
        if (count($arguments) !== 1) {
            throw $this->reject($call, 'count() takes exactly one argument here; COUNT_RECURSIVE is not supported. Write count($list).');
        }

        $subject = $this->translate($arguments[0], $env, $pc);
        $closed = $this->encoding->closedOrder($subject);

        return match (true) {
            $subject->sort->isList() => Smt::listLength($subject),
            $subject->sort->isMap() => Smt::mapLength($subject),
            $subject->sort->isEmptyList() => Smt::int(0),
            $closed !== null => Smt::int(count($closed)),
            $subject->sort->isShape() => throw $this->reject($call, 'count() of an array shape is not supported: the type array{...} does not rule out extra keys. count() is supported on lists.'),
            $subject->sort->isNullable() && $subject->sort->inner?->isList() === true => throw $this->reject($call, sprintf('count() needs a list, not a %s, which may be null here: PHP throws a TypeError for count(null). Check it first with `!== null`.', $subject->sort->describe())),
            $subject->sort->isNullable() && $subject->sort->inner?->isMap() === true => throw $this->reject($call, sprintf('count() needs an array, not a %s, which may be null here: PHP throws a TypeError for count(null). Check it first with `!== null`.', $subject->sort->describe())),
            default => throw $this->reject($call, sprintf('count() is only supported on lists, not on a %s.', $subject->sort->describe())),
        };
    }

    /**
     * `array_sum()` over a `list<int>`: PHP adds from `0` from left to right and turns the sum
     * into a float at the first prefix that leaves the int range. In the body that is an
     * overflow obligation on every prefix, so the term is the exact sum wherever the proof
     * goes on. In a contract it is the mathematical sum, like `+`.
     *
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     */
    private function arraySum(FuncCall $call, array $arguments, array $env, Term $pc): Term
    {
        if (count($arguments) !== 1) {
            throw $this->reject($call, 'array_sum() takes exactly one argument. Write array_sum($list).');
        }

        $subject = $this->translate($arguments[0], $env, $pc);
        if ($subject->sort->isEmptyList()) {
            return Smt::int(0);
        }
        if ($subject->sort->isNullable() && $subject->sort->inner?->isList() === true) {
            throw $this->reject($call, sprintf('array_sum() needs a list, not a %s, which may be null here: PHP throws a TypeError for array_sum(null). Check it first with `!== null`.', $subject->sort->describe()));
        }
        $element = $subject->sort->isList() ? $subject->sort->element : null;
        if ($element?->isFloat() === true) {
            throw $this->reject($call, 'array_sum() of a list<float> is not supported: it returns the int 0 for an empty list and a float otherwise. Add the elements in a foreach, starting from 0.0.');
        }
        if ($element === null || !$element->isInt()) {
            throw $this->reject($call, 'array_sum() is only supported on a list<int>: PHP converts null, bools and numeric strings to numbers, which is not modelled. Add the elements in a foreach.');
        }

        $this->encoding->requireListSum();
        $list = $this->encoding->define('list', $subject);
        if (!$this->isContract || $this->inCall) {
            $this->obligate(ObligationKind::Overflow, $call, $pc, Smt::prefixSumsInRange($list));
        }

        return $this->encoding->define('sum', Smt::prefixSum($list, Smt::listLength($list)));
    }
    /**
     * `array_key_exists($key, $array)` on a list or a map: whether the key is there, even when its value is `null`.
     *
     * @param list<Expr> $arguments
     * @param array<string, Term> $env
     */
    private function arrayKeyExists(FuncCall $call, array $arguments, array $env, Term $pc): Term
    {
        if (count($arguments) !== 2) {
            throw $this->reject($call, 'array_key_exists() takes a key and an array. Write array_key_exists($key, $array).');
        }

        $key = $this->translate($arguments[0], $env, $pc);
        $array = $this->translate($arguments[1], $env, $pc);

        return match (true) {
            $array->sort->isMap() => Smt::mapHasKey($array, $this->mapKeyOf($arguments[0], $array, $key)),
            $array->sort->isShape() && $this->encoding->closedOrder($array) !== null => $this->closedKeyExists($call, $arguments[0], $array, $key),
            $array->sort->isList() => Smt::hasKey($array, $this->listKeyOf($arguments[0], $key)),
            $array->sort->isNullable() && ($array->sort->inner?->isList() === true || $array->sort->inner?->isMap() === true) => throw $this->reject($call, sprintf('array_key_exists() needs an array, not a %s, which may be null here: PHP throws a TypeError for null. Check it first with `!== null`.', $array->sort->describe())),
            $array->sort->isShape() => throw $this->reject($call, 'array_key_exists() on an array shape is not supported: the type array{...} does not rule out extra keys. Read a key that the shape declares, such as $totals[\'net\'].'),
            default => throw $this->reject($call, sprintf('array_key_exists() is only supported on lists and on arrays with keys such as array<string, int>, not on a %s.', $array->sort->describe())),
        };
    }

    private function closedKeyExists(FuncCall $call, Expr $keyExpr, Term $shape, Term $key): Term
    {
        $map = $this->closedToMap($call, $shape);

        return Smt::mapHasKey($map, $this->mapKeyOf($keyExpr, $map, $key));
    }

    private function listKeyOf(Node $at, Term $key): Term
    {
        if (!$key->sort->isInt()) {
            throw $this->reject($at, sprintf(
                'The index of a list must be an int, not a %s: PHP converts some strings and floats to int keys, which is not modelled. Use an int index; for a float, check it and cast it with (int).',
                $key->sort->describe(),
            ));
        }

        return $this->encoding->define('idx', $key);
    }

    private function isArrayFunction(string $name): bool
    {
        return str_starts_with($name, 'array_') || in_array($name, [
            'sort', 'rsort', 'usort', 'uasort', 'uksort', 'asort', 'arsort', 'ksort', 'krsort', 'shuffle', 'range', 'compact',
            'extract', 'implode', 'join', 'explode', 'end', 'reset', 'next', 'prev', 'current', 'key', 'sizeof', 'key_exists',
            'is_array', 'is_list', 'iterator_to_array',
        ], true);
    }

    private function explainUnsupported(Expr $expr): string
    {
        return match (true) {
            $expr instanceof Expr\Assign, $expr instanceof Expr\AssignOp, $expr instanceof Expr\AssignRef
                => 'Assignments are only allowed as standalone statements on local variables.',
            $expr instanceof Expr\MethodCall, $expr instanceof Expr\NullsafeMethodCall
                => 'Method calls and instantiations are not part of the verified subset yet: side effects cannot be ruled out.',
            $expr instanceof Expr\Empty_
                => 'empty() relies on truthiness; write count($list) === 0.',
            $expr instanceof Cast
                => 'Only (int), (float) and (string) casts are supported.',
            $expr instanceof Expr\Closure, $expr instanceof Expr\ArrowFunction
                => 'Closures are not supported in verified methods.',
            $expr instanceof Expr\Include_, $expr instanceof Expr\Eval_, $expr instanceof Expr\Exit_, $expr instanceof Expr\Print_, $expr instanceof Expr\ShellExec
                => 'Side effects and dynamic code are forbidden in verified methods.',
            default => sprintf('Expression %s is not part of the verified subset.', $expr->getType()),
        };
    }
}

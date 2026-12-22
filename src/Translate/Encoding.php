<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Smt\EnumSort;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Smt\Sort;
use PhpstanContracts\Smt\SortKind;
use PhpstanContracts\Smt\Term;
use LogicException;

/**
 * Everything the solver needs for one method: declarations and definitions in
 * order, the safety obligations, and the postconditions to refute.
 */
final class Encoding
{
    /** @var list<Obligation> */
    public array $obligations = [];

    /** @var list<EnsuresCheck> */
    public array $ensures = [];

    /**
     * Checked after the postconditions and never assumed by them, so that a bad
     * return value is reported through the contract that states why it is bad.
     */
    public ?Obligation $returnTypeCheck = null;

    /** @var list<ThrowsCheck> */
    public array $throwsChecks = [];

    /** @var list<NamedSymbol> */
    public array $inputs = [];

    public ?NamedSymbol $result = null;

    /** @var list<NamedSymbol> */
    public array $returnMarkers = [];

    private int $counter = 0;

    /** @var list<array{int, int, int}> the loops being translated: line, iteration and bound */
    private array $loops = [];

    /** @var array<int, LoopBound> the loops the script unrolls, by line */
    private array $unrolledLoops = [];

    /** @var array<'product'|'division'|'modulo', string> the first operation of each non-linear kind, as written */
    private array $nonLinearOperations = [];

    /** @var array<int, int> the nesting depth of each unrolled loop by line, 0 for an outermost one */
    private array $loopDepths = [];

    /** @var int the copies of a loop body that the script holds, the iterations of the inner loops counted in each iteration of the outer ones */
    private int $unrolledIterations = 0;

    /** @var int the non-linear operations met while translating, once per copy of a loop body */
    private int $nonLinearCount = 0;

    /** @var int the divisions and modulos by a variable met inside an unrolled loop, once per copy of its body */
    private int $divisionsInLoops = 0;

    /** @var array{string, int, string}|null the length of the list that drives the outermost unrolling, its bound and the list as written */
    private ?array $splitLength = null;

    /** Command count when {@see self::$splitLength} was recorded, so a split script includes the list's declaration. */
    private ?int $splitLengthBoundary = null;

    /** Whether any sort declared or registered in this encoding contains a `Float64`. */
    private bool $usesFloat = false;

    /** @var list<int> command count when each obligation was added, parallel to {@see self::$obligations} */
    private array $obligationBoundaries = [];

    /** @var list<int> command count when each return marker was declared, parallel to {@see self::$returnMarkers} */
    private array $returnMarkerBoundaries = [];

    /** Whether the script holds a loop, which gets the solver option of the retry. */
    public bool $needsSolverFallback = false;

    /** Whether `sum_List_Int` is used, so that the script declares it and the range lemma. */
    private bool $listSumRequired = false;

    /** @var list<array{Term, int, int}> input lists of ints with both bounds: the list and its bounds */
    private array $boundedInputLists = [];

    /** @var array<string, Sort> datatypes in the order they must be declared */
    private array $datatypes = [];

    /** @var array<string, array{EnumSort, 'value'|'name'}> */
    private array $enumFunctions = [];

    /** @var list<Term> */
    private array $returnConditions = [];

    /** @var list<string> */
    private array $commands = [];

    private ?int $assumptionBoundary = null;
    private readonly MapKeys $mapKeys;

    private readonly DomainBuilder $domains;

    /** @var array<string, true> the maps defined from maps that have their key instances, by SMT text (see {@see self::registerMap()}) */
    private array $derivedMaps = [];

    /** @var array<string, VarSpec> the element type of the input lists, by SMT text of the list (see {@see self::registerInput()}) */
    private array $inputListElements = [];

    private readonly IntervalProver $intervals;

    /** @var array<string, list<string>> the keys, in the order written, of the array shapes that are exactly a literal, by SMT text */
    private array $closed = [];

    /** @var array<string, list<Term>> the elements of the lists that are exactly a literal, by SMT text */
    private array $literalLists = [];

    /** The lowest and highest PHP_VERSION_ID the analysed code can run on, null when unbounded. */
    private ?int $phpVersionMin = null;
    private ?int $phpVersionMax = null;

    /** Which algorithm of round() ({@see PhpRound}) the PHP that runs the code has, when the versions allow several. */
    public ?NamedSymbol $roundAlgorithm = null;

    /** @var array<string, Term> the result of trim() by the characters it strips and its subject */
    private array $trimmed = [];

    /** The command count when {@see self::$roundAlgorithm} was declared. */
    private int $roundAlgorithmBoundary = 0;

    /**
     * The encoding of the same method for lists of any length, when a loop has no bound and the method could be
     * encoded that way. Its proof makes this one needless; when it fails, this one says what the method does.
     */
    public ?Encoding $anyLength = null;

    /** Whether a loop is over a list that nothing bounds, so that unrolling it cannot cover every list. */
    public bool $hasUnboundedLoop = false;

    /**
     * @param Induction|null $induction translates the loops without a bound as one arbitrary iteration, null to unroll them
     * @param NullVariables $nulls the types found for the variables that start as null
     */
    public function __construct(
        public readonly ?Induction $induction = null,
        public readonly NullVariables $nulls = new NullVariables(),
    ) {
        $this->domains = new DomainBuilder();
        $this->mapKeys = new MapKeys($this->domains);
        $this->intervals = new IntervalProver();
    }

    public function setPhpVersions(?int $min, ?int $max): void
    {
        $this->phpVersionMin = $min;
        $this->phpVersionMax = $max;
    }

    /**
     * @return array{int|null, int|null}
     */
    public function phpVersions(): array
    {
        return [$this->phpVersionMin, $this->phpVersionMax];
    }

    /**
     * One unknown for the whole method, one of $algorithms: every call to round() runs on the same PHP.
     *
     * @param non-empty-list<PhpRound::PHP*> $algorithms
     */
    public function roundAlgorithm(array $algorithms): Term
    {
        if ($this->roundAlgorithm === null) {
            $symbol = $this->fresh('round_php', Sort::int());
            $this->assert(Smt::any(...array_map(static fn (int $algorithm): Term => Smt::eq($symbol, Smt::int($algorithm)), $algorithms)));
            $this->roundAlgorithm = new NamedSymbol($symbol->smt, 'round', Sort::int());
            $this->roundAlgorithmBoundary = count($this->commands);
        }

        return Smt::symbol($this->roundAlgorithm->smtName, Sort::int());
    }

    /**
     * trim($subject, $characters): the one string that is left when characters of the set are taken from both ends of
     * the subject until neither end is one. Every string has exactly one, so naming it excludes no input.
     */
    public function trimmed(Term $subject, string $characters): Term
    {
        if ($characters === '') {
            return $subject;
        }
        // By the term as it was given: naming a property read makes a new symbol each time.
        $key = $characters . '|' . $subject->smt;
        if (!isset($this->trimmed[$key])) {
            $subject = $this->define('s', $subject);
            $before = $this->fresh('before', Sort::string());
            $trimmed = $this->fresh('trimmed', Sort::string());
            $after = $this->fresh('after', Sort::string());
            $this->assert(Smt::eq($subject, Smt::concat($before, Smt::concat($trimmed, $after))));
            $this->assert(Smt::isTrimmed($before, $trimmed, $after, $characters));
            $this->trimmed[$key] = $trimmed;
        }

        return $this->trimmed[$key];
    }

    /**
     * Records a sort that needs a datatype declaration, after the sorts it depends on.
     */
    public function registerSort(Sort $sort): void
    {
        if (!$this->usesFloat && $sort->containsFloat()) {
            $this->usesFloat = true;
        }
        $registered = $this->datatypes[$sort->smt] ?? null;
        if ($registered !== null) {
            if (
                $registered->enum?->className !== $sort->enum?->className
                || $registered->record?->className !== $sort->record?->className
                || $registered->shape?->keys() !== $sort->shape?->keys()
                || $registered->union?->describe() !== $sort->union?->describe()
            ) {
                throw new LogicException(sprintf('Two classes share the SMT sort %s.', $sort->smt));
            }

            return;
        }

        switch ($sort->kind) {
            case SortKind::Enum:
                break;
            case SortKind::Nullable:
                if ($sort->inner !== null) {
                    $this->registerSort($sort->inner);
                }
                break;
            case SortKind::Record:
                if ($sort->record !== null) {
                    foreach ($sort->record->fields as $field) {
                        $this->registerSort($field);
                    }
                }
                break;
            case SortKind::List:
                if ($sort->element !== null) {
                    $this->registerSort($sort->element);
                }
                break;
            case SortKind::Map:
                if ($sort->element !== null) {
                    $this->registerSort($sort->element);
                }
                break;
            case SortKind::Union:
                if ($sort->union !== null) {
                    foreach ($sort->union->members as $member) {
                        $this->registerSort($member->sort);
                    }
                }
                break;
            case SortKind::Shape:
                if ($sort->shape !== null) {
                    foreach ($sort->shape->fields as $field) {
                        $this->registerSort($field);
                    }
                }
                break;
            default:
                return;
        }

        $this->datatypes[$sort->smt] = $sort;
    }

    /**
     * @param 'value'|'name' $function
     */
    public function requireEnumFunction(EnumSort $enum, string $function): void
    {
        $this->enumFunctions[$enum->smtName . ':' . $function] = [$enum, $function];
    }

    /**
     * Notes the input lists of ints whose elements have both bounds, which get the range
     * lemma of `array_sum()` (see {@see self::requireListSum()}), and the type of the elements of
     * every input list (see {@see self::inputListElement()}). Looks through records
     * and array shapes, not through nullables or nested lists.
     */
    public function registerInput(Term $term, VarSpec $spec): void
    {
        switch ($spec->sort->kind) {
            case SortKind::List:
                if ($spec->element !== null) {
                    $this->inputListElements[$term->smt] = $spec->element;
                }
                if ($spec->element !== null && $spec->element->sort->isInt() && $spec->element->min !== null && $spec->element->max !== null) {
                    $this->boundedInputLists[] = [$term, $spec->element->min, $spec->element->max];
                    $this->intervals->boundElements($term->smt, $spec->element->min, $spec->element->max);
                }
                break;
            case SortKind::Record:
                foreach ($spec->fields as $name => $field) {
                    $this->registerInput(Smt::field($term, (string) $name), $field);
                }
                break;
            case SortKind::Shape:
                foreach ($spec->fields as $key => $field) {
                    $this->registerInput(Smt::shapeField($term, (string) $key), $field);
                }
                break;
            default:
                break;
        }
    }

    /**
     * `array_sum()` over a `list<int>` is used: the script declares `sum_List_Int`, and asserts
     * for every input list of bounded ints that the sum of its first `n` elements is between
     * `n * lo` and `n * hi`. That is a theorem of the domain (it follows by induction, which Z3
     * does not do on its own), so it adds no assumption.
     */
    public function requireListSum(): void
    {
        $this->needsSolverFallback = true;
        if ($this->listSumRequired) {
            return;
        }
        $this->listSumRequired = true;
        foreach ($this->boundedInputLists as [$list, $min, $max]) {
            $this->registerSort($list->sort);
            $count = Smt::symbol('n!0', Sort::int());
            $sum = Smt::prefixSum($list, $count);
            $this->assert(Smt::forall('n!0', Smt::implies(
                Smt::all(Smt::compare('<=', Smt::int(0), $count), Smt::compare('<=', $count, Smt::listLength($list))),
                Smt::all(
                    Smt::compare('<=', Smt::arithmetic('*', Smt::int($min), $count), $sum),
                    Smt::compare('<=', $sum, Smt::arithmetic('*', Smt::int($max), $count)),
                ),
            ), [$sum]));
        }
    }

    public function usesFloat(): bool
    {
        return $this->usesFloat;
    }

    public function obligationBoundary(int $position): int
    {
        return $this->obligationBoundaries[$position] ?? count($this->commands);
    }

    public function splitLengthBoundary(): int
    {
        return $this->splitLengthBoundary ?? count($this->commands);
    }

    public function listSumRequired(): bool
    {
        return $this->listSumRequired;
    }

    public function fresh(string $hint, Sort $sort): Term
    {
        $term = $this->declare($hint, $sort);
        if ($sort->isMap()) {
            $this->registerMap($term);
        }

        return $term;
    }

    /**
     * A fresh map that only fills the cells of a map literal that no PHP code reads (see {@see Smt::mapLiteral()}):
     * it is not a PHP array, so it gets no key instance.
     */
    public function freshLiteralBase(Sort $map): Term
    {
        if (!$map->isMap()) {
            throw new LogicException('Expected a map sort, got ' . $map->describe() . '.');
        }

        return $this->declare('base', $map);
    }

    private function declare(string $hint, Sort $sort): Term
    {
        if ($sort->containsNull()) {
            throw new LogicException('A value whose type contains the null literal type cannot be declared: ' . $sort->describe());
        }
        $this->registerSort($sort);

        $name = preg_replace('/[^A-Za-z0-9_]/', '_', $hint) . '@' . ++$this->counter;
        $this->commands[] = sprintf('(declare-const %s %s)', $name, $sort->smt);

        return Smt::symbol($name, $sort);
    }

    /**
     * Tells the encoding that a map term exists, so that the link between its keys and their
     * positions is asserted for every key term of the method (see {@see MapKeys}). `$input` is
     * the type of a map that comes from the caller, whose key and value domains then hold at
     * every key too; `$guard` is the condition under which the term is a real map (a map inside a
     * nullable is only one when the nullable is set).
     *
     * A map defined as a literal, a write or a choice between maps that already have their instances needs none
     * of its own: its definition carries them over, at every key (see {@see self::define()}).
     */
    public function registerMap(Term $map, ?VarSpec $input = null, ?Term $guard = null): void
    {
        if ($input === null && isset($this->derivedMaps[$map->smt])) {
            return;
        }
        foreach ($this->mapKeys->addMap($map, $input, $guard) as $instance) {
            $this->assert($instance);
        }
    }

    /**
     * Tells the encoding that `$target` is the copy of `$source` with each value turned into a wider type by `$inject`.
     *
     * @param \Closure(Term): Term $inject
     */
    public function registerWidenedMap(Term $target, Term $source, \Closure $inject): void
    {
        foreach ($this->mapKeys->addLink($target, $source, $inject) as $instance) {
            $this->assert($instance);
        }
    }

    /**
     * Tells the encoding that a key term is used with the maps of the method.
     */
    public function registerKey(Term $key): void
    {
        foreach ($this->mapKeys->addKey($key) as $instance) {
            $this->assert($instance);
        }
    }

    /**
     * Records that a shape term is exactly the array literal that built it, with these keys in this order: unlike
     * a shape received from outside, it has no other key, and its order is known, so it can become an
     * `array<string, V>` where a map is needed.
     *
     * @param list<string> $order
     */
    public function markClosed(Term $shape, array $order): void
    {
        $this->closed[$shape->smt] = $order;
    }

    /**
     * Records that a list term is exactly the literal that built it, with these elements.
     *
     * @param list<Term> $elements
     */
    public function markLiteralList(Term $list, array $elements): void
    {
        $this->literalLists[$list->smt] = $elements;
    }

    /**
     * The elements of a list that is exactly a literal, or null for any other term.
     *
     * @return list<Term>|null
     */
    public function literalElements(Term $list): ?array
    {
        return $this->literalLists[$list->smt] ?? null;
    }

    /**
     * The keys, in the order written, of a shape that is exactly a literal, or null for any other term.
     *
     * @return list<string>|null
     */
    public function closedOrder(Term $term): ?array
    {
        return $term->sort->isShape() ? ($this->closed[$term->smt] ?? null) : null;
    }

    public function define(string $hint, Term $value): Term
    {
        if ($value->atomic) {
            // `none_Opt_List_Int` is an atom whose datatype nothing else may have declared.
            $this->registerSort($value->sort);

            return $value;
        }

        if ($value->sort->isMap() && $this->carriesKeyInstances($value)) {
            $symbol = $this->declare($hint, $value->sort);
            $this->derivedMaps[$symbol->smt] = true;
        } else {
            $symbol = $this->fresh($hint, $value->sort);
        }
        $this->commands[] = '(assert ' . Smt::eq($symbol, $value)->smt . ')';
        $this->intervals->define($symbol->smt, $value->smt);
        if (isset($this->inputListElements[$value->smt])) {
            $this->inputListElements[$symbol->smt] = $this->inputListElements[$value->smt];
        }

        return $symbol;
    }

    /**
     * A value of which only the type is known: what a variable holds when an arbitrary iteration of a loop starts, or
     * when the loop ends. Only what is true of every value of the type is asserted, so whatever the rest of the script
     * says, the value a real run has is still possible.
     */
    public function anyValue(string $hint, Sort $sort): Term
    {
        $value = $this->fresh($hint, $sort);
        $spec = DomainBuilder::anyValueOf($sort);
        if ($spec !== null) {
            $this->assert($this->domains->constraint($spec, $value, true));
            if ($sort->isMap()) {
                $this->registerMap($value, $spec);
            }
            if ($sort->isList() && $spec->element !== null) {
                $this->inputListElements[$value->smt] = $spec->element;
            }
        }

        return $value;
    }

    /**
     * The type of the elements of a list that comes from the caller, or of one of {@see self::anyValue()}, or null for any other list. The domain of
     * that type holds at every key below the count of the list: it is asserted as a quantifier over the keys.
     */
    public function inputListElement(Term $list): ?VarSpec
    {
        return $this->inputListElements[$list->smt] ?? null;
    }

    /**
     * Asserts the domain of an element of such a list on the term that holds it, where `$guard` implies that its
     * key is below the count. It is an instance of the quantifier of the domain of the list, so it is true of every
     * call; Z3 does not always find it on its own when the element is only read through other symbols.
     */
    public function assertInputElement(VarSpec $element, Term $item, Term $guard): void
    {
        $this->assert(Smt::implies($guard, $this->domains->constraint($element, $item, true)));
    }

    /**
     * Whether a map value is built only from maps whose key instances are asserted, so that its own follow from its
     * definition: a literal sets every position it has, and a write or a choice keeps the positions of its sources.
     */
    private function carriesKeyInstances(Term $value): bool
    {
        if ($value->mapSources === null) {
            return false;
        }
        foreach ($value->mapSources as $source) {
            if (!isset($this->derivedMaps[$source]) && !$this->mapKeys->hasMap($source)) {
                return false;
            }
        }

        return true;
    }

    public function assert(Term $term): void
    {
        if (!$term->isTrue()) {
            $this->commands[] = '(assert ' . $term->smt . ')';
            if ($this->assumptionBoundary === null) {
                $this->intervals->assume($term->smt);
            }
        }
    }

    public function declareInput(string $phpName, Sort $sort): Term
    {
        $term = $this->fresh($phpName, $sort);
        $this->inputs[] = new NamedSymbol($term->smt, $phpName, $sort);

        return $term;
    }

    public function declareResult(Sort $sort): Term
    {
        $term = $this->fresh('result', $sort);
        $this->result = new NamedSymbol($term->smt, 'result', $sort);

        return $term;
    }

    public function recordReturn(Term $reached, Term $value, int $line): void
    {
        if ($this->result === null) {
            throw new LogicException('Result must be declared before recording returns.');
        }

        $this->assert(Smt::implies(
            $reached,
            Smt::eq(Smt::symbol($this->result->smtName, $this->result->sort), $value),
        ));

        $this->returnConditions[] = $reached;

        $marker = $this->fresh('return', Sort::bool());
        $this->assert(Smt::eq($marker, $reached));
        $this->returnMarkers[] = new NamedSymbol($marker->smt, 'return', Sort::bool(), $line);
        $this->returnMarkerBoundaries[] = count($this->commands);
    }

    /**
     * Condition under which the method returns normally.
     */
    public function anyReturn(): Term
    {
        return Smt::any(...$this->returnConditions);
    }

    /**
     * Marks the end of the parameter domains and `#[Requires]` clauses. The satisfiability
     * check of the assumptions only needs what comes before it: the body defines values
     * from the inputs and cannot make them unsatisfiable.
     */
    public function endAssumptions(): void
    {
        $this->assumptionBoundary = count($this->commands);
    }

    public function assumptionBoundary(): ?int
    {
        return $this->assumptionBoundary;
    }

    /**
     * Adds the obligation, unless the bounds of the ints involved already settle it.
     */
    public function require(Obligation $obligation): void
    {
        if (!$this->isSettledByBounds($obligation->pathCondition, $obligation->goal)) {
            $this->addObligation($obligation);
        }
    }

    /**
     * Whether the bounds of the ints involved settle the goal wherever the path condition holds, see
     * {@see IntervalProver}. Z3 would answer `unsat` to such an obligation, so it needs not be asked.
     */
    public function isSettledByBounds(Term $pathCondition, Term $goal): bool
    {
        return $this->intervals->proves($pathCondition->smt, $goal->smt);
    }

    public function addObligation(Obligation $obligation): void
    {
        if ($obligation->goal->isTrue() || $obligation->pathCondition->isFalse()) {
            return;
        }

        $this->obligations[] = $this->loops === [] ? $obligation : $obligation->inIterations(array_map(
            static fn (array $frame): array => [$frame[0], $frame[1]],
            $this->loops,
        ));
        $this->obligationBoundaries[] = count($this->commands);
    }

    /**
     * Starts translating iteration `$iteration` (0-based) of the `foreach` at `$line`, which is
     * unrolled `$bound` times. The obligations added until {@see self::leaveIteration()} are
     * stamped with it, and the loops inside it count towards the size of the unrolling.
     */
    /** @var array<int, true> the lines of the foreach loops over a map */
    private array $mapLoops = [];

    /** @var array<string, true> the fields of records that the method or its contracts read, as "record sort|field" */
    private array $fieldReads = [];

    public function noteFieldRead(string $recordSort, string $field): void
    {
        $this->fieldReads[$recordSort . '|' . $field] = true;
    }

    /**
     * @return array<string, true>
     */
    public function fieldReads(): array
    {
        return $this->fieldReads;
    }

    public function noteMapLoop(int $line): void
    {
        $this->mapLoops[$line] = true;
    }

    public function isMapLoop(int $line): bool
    {
        return isset($this->mapLoops[$line]);
    }

    public function enterIteration(int $line, int $iteration, int $bound): void
    {
        $this->loops[] = [$line, $iteration, $bound];
        ++$this->unrolledIterations;
    }

    public function leaveIteration(): void
    {
        array_pop($this->loops);
    }

    /**
     * The bounds of the loops being translated, outermost first.
     *
     * @return list<int>
     */
    public function enclosingBounds(): array
    {
        return array_map(static fn (array $frame): int => $frame[2], $this->loops);
    }

    /**
     * Notes that the `foreach` at `$line` is unrolled. A loop inside another is met once per
     * iteration of the outer one, and counts once, with its largest bound.
     */
    public function noteUnrolledLoop(int $line, LoopBound $loop): void
    {
        $this->loopDepths[$line] = max($this->loopDepths[$line] ?? 0, count($this->loops));
        $known = $this->unrolledLoops[$line] ?? null;
        if ($known === null || $known->iterations < $loop->iterations) {
            $this->unrolledLoops[$line] = $loop;
        }
    }

    /**
     * Notes the list that an outermost loop iterates, for a split of a check by its length. Among
     * several, the one with the largest bound is kept: it is the one that costs the most.
     *
     * @param string $length the SMT term of the length of the list
     */
    public function noteSplitLength(string $length, int $bound, string $subject): void
    {
        if ($this->splitLength === null || $this->splitLength[1] < $bound) {
            $this->splitLength = [$length, $bound, $subject];
            $this->splitLengthBoundary = count($this->commands);
        }
    }

    /**
     * @return array{string, int, string}|null the SMT term of the length, the bound of the unrolling and the list as written
     */
    public function splitLength(): ?array
    {
        return $this->splitLength;
    }

    /**
     * The loops the script unrolls, which make the length of each iterated list part of every check.
     *
     * @return array<int, LoopBound> by line
     */
    public function unrolledLoops(): array
    {
        return $this->unrolledLoops;
    }

    /**
     * Notes an operation that is not linear, which Z3 decides only in part: the product of two
     * terms that are not constants, or a division or a modulo by one. `$source` is the code as
     * written; the first one of each kind is kept to show in a message.
     *
     * @param 'product'|'division'|'modulo' $kind
     */
    public function noteNonLinear(string $kind, string $source): void
    {
        $this->nonLinearOperations[$kind] ??= $source;
        ++$this->nonLinearCount;
        if ($kind !== 'product' && $this->loops !== []) {
            ++$this->divisionsInLoops;
        }
    }

    /**
     * @return array<int, int> the nesting depth of each unrolled loop by line, 0 for an outermost one
     */
    public function loopDepths(): array
    {
        return $this->loopDepths;
    }

    /**
     * The copies of a loop body in the script: a loop of 5 iterations holding a loop of 5 has 30.
     */
    public function unrolledIterations(): int
    {
        return $this->unrolledIterations;
    }

    /**
     * The non-linear operations in the translated body, one per copy of a loop body that holds them.
     */
    public function nonLinearCount(): int
    {
        return $this->nonLinearCount;
    }

    /**
     * The divisions and modulos by a variable inside the copies of loop bodies, which are what makes
     * a proof over a list of symbolic length hard: each one sits behind the choice of the length.
     */
    public function divisionsInLoops(): int
    {
        return $this->divisionsInLoops;
    }

    /**
     * @return array<'product'|'division'|'modulo', string> the first operation of each kind, as written
     */
    public function nonLinearOperations(): array
    {
        return $this->nonLinearOperations;
    }

    /**
     * @return list<string>
     */
    public function commands(): array
    {
        return $this->commands;
    }

    /**
     * @return list<Sort>
     */
    public function datatypes(): array
    {
        return array_values($this->datatypes);
    }

    /**
     * @return list<array{EnumSort, 'value'|'name'}>
     */
    public function enumFunctions(): array
    {
        return array_values($this->enumFunctions);
    }

    /**
     * The terms to ask Z3 for after a satisfiable check: the observed symbols, then the
     * probes that read the lists inside them, since the model of a list is not
     * something to interpret (see {@see ProbePlanner}).
     *
     * @return list<string>
     */
    public function observedTerms(): array
    {
        $planner = new ProbePlanner();
        $terms = [];
        foreach ($this->observedSymbols() as $symbol) {
            $terms[] = $symbol->smtName;
            array_push($terms, ...$planner->probes($symbol->smtName, $symbol->sort));
        }

        return $terms;
    }

    /**
     * The observed terms for symbols already declared within the first `$commandBoundary` commands.
     *
     * @return list<string>
     */
    public function observedTermsUpTo(int $commandBoundary): array
    {
        if ($commandBoundary >= count($this->commands)) {
            return $this->observedTerms();
        }

        $planner = new ProbePlanner();
        $terms = [];
        foreach ($this->inputs as $symbol) {
            $terms[] = $symbol->smtName;
            array_push($terms, ...$planner->probes($symbol->smtName, $symbol->sort));
        }
        if ($this->result !== null) {
            $terms[] = $this->result->smtName;
            array_push($terms, ...$planner->probes($this->result->smtName, $this->result->sort));
        }
        foreach ($this->returnMarkers as $index => $marker) {
            if (($this->returnMarkerBoundaries[$index] ?? 0) <= $commandBoundary) {
                $terms[] = $marker->smtName;
            }
        }
        if ($this->roundAlgorithm !== null && $this->roundAlgorithmBoundary <= $commandBoundary) {
            $terms[] = $this->roundAlgorithm->smtName;
        }

        return $terms;
    }

    /**
     * The terms among {@see self::observedTerms()} that are the length of a list, which a
     * counterexample can be asked to keep short.
     *
     * @return list<string>
     */
    public function lengthProbes(?int $commandBoundary = null): array
    {
        $terms = $commandBoundary === null ? $this->observedTerms() : $this->observedTermsUpTo($commandBoundary);

        return array_values(array_filter($terms, static fn (string $term): bool => ProbePlanner::isLength($term)));
    }

    /**
     * Symbols whose value is read back from a counterexample.
     *
     * @return list<NamedSymbol>
     */
    public function observedSymbols(): array
    {
        return [
            ...$this->inputs,
            ...($this->result === null ? [] : [$this->result]),
            ...$this->returnMarkers,
            ...($this->roundAlgorithm === null ? [] : [$this->roundAlgorithm]),
        ];
    }
}

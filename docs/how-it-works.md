# How it works

A checked method goes through four steps:

```
PHP method + attributes
   │  parse contracts, read parameter types from PHPStan
   ▼
symbolic execution of the body, in SSA form
   │  produces definitions, safety obligations and the postconditions to refute
   ▼
one SMT-LIB script, written to a file that Z3 reads
   │  one check per obligation, one per #[Ensures]
   ▼
unsat -> nothing is reported      sat -> a counterexample is turned into a PHPStan error
```

The rule is a normal `PHPStan\Rules\Rule` on `InClassMethodNode`. Parameter types, including PHPDoc ranges such as `int<1, 365>`, come from PHPStan's `Scope`, so the proof uses the same types that the rest of your analysis does.

## A complete example

```php
/**
 * @param int<0, 100000> $price
 * @param int<0, 100> $percent
 */
#[Ensures('$result >= 0 && $result <= $price')]
public static function discounted(int $price, int $percent): int
{
    if ($percent > 50) {
        $percent = 50;
    }

    return $price - intdiv($price * $percent, 100);
}
```

The extension generates this script (a prelude that defines `php_intdiv` and `php_mod` is omitted). First the inputs, with the domains that their types give them, and the declaration of the result:

```smt
(declare-const price@1 Int)
(assert (and (>= price@1 0) (<= price@1 100000)))
(declare-const percent@2 Int)
(assert (and (>= percent@2 0) (<= percent@2 100)))
(declare-const result@3 Int)
```

Then the first check, `@@0`, which asks whether any input satisfies the assumptions. It comes before the body on purpose: the body only defines values from the inputs, so it cannot change the answer, and leaving it out keeps this check cheap even when the body is expensive to reason about.

```smt
(echo "@@0")
(check-sat)
```

Then the body, in SSA form:

```smt
(declare-const cond@4 Bool)
(assert (= cond@4 (> percent@2 50)))
(declare-const pc@5 Bool)
(assert (= pc@5 (not cond@4)))
(declare-const percent@6 Int)
(assert (= percent@6 (ite cond@4 50 percent@2)))
(declare-const pc@7 Bool)
(assert (= pc@7 (or cond@4 pc@5)))
(declare-const t@8 Int)
(assert (= t@8 (* price@1 percent@6)))
(declare-const t@9 Int)
(assert (= t@9 (php_intdiv t@8 100)))
(declare-const t@10 Int)
(assert (= t@10 (- price@1 t@9)))
(assert (or (not pc@7) (= result@3 t@10)))
(declare-const return@11 Bool)
(assert (= return@11 pc@7))
```

Then one check per safety condition that the bounds of the inputs do not already settle. Here they settle all of them: `price@1` is at most 100000 and `percent@6` at most 100, so `$price * $percent` fits in an `int`, and so do the quotient and the difference (see [Safety obligations](#safety-obligations)). Without the bound on `$price`, the overflow of the product would be the check `@@1`:

```smt
(echo "@@1")
(push 1)
(assert (and pc@7 (not (and (>= t@8 (- 9223372036854775808)) (<= t@8 9223372036854775807)))))
(check-sat)
(get-value (price@1 percent@2 result@3 return@11))
(pop 1)
(assert (or (not pc@7) (and (>= t@8 (- 9223372036854775808)) (<= t@8 9223372036854775807))))
```

The last check is the contract, which is `@@1` here:

```smt
(echo "@@1")
(push 1)
(assert (not (and (>= result@3 0) (<= result@3 price@1))))
(check-sat)
(get-value (price@1 percent@2 result@3 return@11))
(pop 1)
```

Z3 answers `unsat`, so the method is proven and PHPStan reports nothing.

## Symbolic execution and SSA

The body is not translated statement by statement into logic. It is executed symbolically, and every assignment creates a new constant:

- `$percent = 50` creates `percent@6`, leaving `percent@2` (the value on entry) untouched. In SSA form each name is assigned once, so the solver never has to reason about "the value of `$percent` at line 14".
- At the end of an `if`, a variable that differs between the branches is merged with `ite`: `percent@6 = (ite cond@4 50 percent@2)`. This plays the role of the phi node of compiler theory.
- `pc@N` is the **path condition**, the condition under which control reaches this point. A `return` records `pc => result = value` and then makes the rest of the code unreachable, which is how early returns work: `pc@5` is the path that did not take the `if`, and `pc@7` is `cond@4 or pc@5`.
- `return@11` is a marker that is true when this `return` is the one taken. It is what lets the counterexample say `(return at line 67)`.

Terms are named after the PHP variable plus a counter (`percent@6`), and every sub-expression with an obligation gets a constant of its own (`t@8`). The script therefore grows linearly with the method, whatever its nesting.

## Safety obligations

Mathematical integers do not overflow, PHP's do, so a proof about `price * percent` is only meaningful if the product is shown to fit. Every integer `+`, `-`, `*`, unary `-`, `abs()` and `intdiv()` gets an overflow obligation, every `intdiv()`, `%` and float `/` a non-zero divisor obligation, every `Enum::from()` a valid-backing-value obligation and every `(int)` of a float a representable-value obligation, each stated under the path condition of the line that contains it. A `match` without a `default` gets an exhaustiveness obligation, and a method that can fall off its end a missing-return obligation.

Obligations are checked in order and **a checked obligation is assumed afterwards** (the `(assert (or (not pc@7) ...))` lines). One mistake is therefore reported once and not again in every later check. This is sound because any failing check already makes the method fail.

**What the bounds settle is not asked.** Before an obligation is added, the lower and upper bounds of the ints in it are computed from the same terms that Z3 would get: the domains of the inputs and of the elements of an input list, the `#[Requires]`, the definitions, and the path condition. When the bounds alone prove it, such as `$i + 1` with `$i` in `int<0, 100>` or a divisor under `$divisor > 0`, the script does not hold it. The computation uses only what the script asserts before the check, so Z3 could only have answered `unsat`, and the assumption that would follow already follows from the script: no other answer changes. It can only prove. A bound that does not fit in an `int`, an operation that it does not know or a path that is too long leaves the obligation to Z3.

## Contract expressions

Contracts go through the same translator as the body, so a contract can never mean something different from the code it describes. Two differences:

- Arithmetic in a contract is unbounded, so no overflow check is generated for it, except in the receiver and the arguments of a call: the called method takes PHP values, and its body is translated in place with its own checks.
- `$result` refers to the returned value, and parameters refer to their values on entry.

The first check, `@@0`, expects `sat`. It asks whether any input satisfies the parameter types and every `#[Requires]`, and it is the only check that does not look at the body. If the answer is `unsat`, the preconditions contradict each other and every other check would pass for the wrong reason, so the extension reports `contracts.contradictoryRequires`. If the answer is `unknown`, the extension cannot tell, and it reports `contracts.unknown` on the method line next to the results of the other checks, since every proof among them may be vacuous.

Z3 skips a command that it cannot run, prints an error, and goes on. A skipped assertion only makes the problem weaker, but nothing would say so, so any error in the output fails the method with `contracts.solver`. The one expected error is the missing model of the `get-value` that follows an `unsat` or `unknown` answer.

## Counterexamples

For a `sat` answer, `(get-value ...)` returns a value for every parameter, for the result and for the `return@N` markers. A parameter that the formula does not constrain still gets a value. The extension prints the parameters, the result, and the line of the marker that is true:

```
Counterexample: $totalItems = 100000000, $perPage = 1000 => $result = 100001 (return at line 36).
```

The values are an input that exists, found by the solver, which satisfies every assumption, takes the path through the `return` at that line, and breaks the contract. Z3 may print other values that do the same: another run or another build can give `$perPage = 1`, for example, which is also valid.

## Nullable values and null checks

A nullable value is an SMT datatype with two constructors, `none` and `some`. `$x === null` is `(= x none)`, and reading the value is `(val x)`, which has no meaning when `x` is `none`.

To keep that safe, the value can only be read where a null check has been seen. The symbolic executor tracks, next to each variable, a **narrowed view**: after `if ($x !== null)` the view of `x` is the constant `nn@7 = (val x)`, a plain `Int` that arithmetic accepts. The variable itself keeps its nullable term, so that the two branches of an `if` can be merged back into one `ite` of the nullable type, and narrowing follows each path:

- an early `return` leaves only the other branch alive, so the rest of the method sees the narrowed view;
- when both branches narrow the same variable, the merge narrows it to the `ite` of the two views, which is how `if ($x === null) { $x = 5; }` leaves `$x` known to be non-null;
- an assignment forgets the view, and fields are forgotten with their object (`dto->field` entries go with `dto`).

The same narrowing runs inside a single expression, for `&&`, `||`, `?:`, `??` and the arms of `match (true)`, and inside `implies()`, where the conclusion is read under the premise. An arm of `match (true)` with several conditions runs when any one of them holds, like `||`, so only an arm with a single condition is narrowed by it; the arms after it are narrowed by every condition being false.

## Data classes

A readonly data class is a datatype with one constructor whose arguments are its `public readonly` properties, in order, and one accessor per property. Other properties, such as the mutable state of a framework base class, are not part of the datatype, and a read of one is rejected before anything is sent to the solver. `$cart->coupon->percent` is a chain of accessors, `new Receipt(a, b, c)` is the constructor, and the ranges that PHPDoc declares on properties become assumptions on every input of that class and goals on every returned one.

A class whose constructor contains logic cannot be built in a verified method, because the logic could throw and the translation would not see it. The constructor can be declared in any file: the proof reads it there, and is redone when it changes, see [The result cache](#the-result-cache). The class can still be received as a parameter: an instance only exists if its constructor accepted it, so nothing more than the property types is assumed. That also needs every modelled property to be set in every instance, which is why only the properties promoted by a constructor that no subclass can skip (the class or the constructor is `final`) are part of the datatype.

The name of each datatype, constructor and accessor is derived from the PHP names so that two different names never meet in the script: `\` becomes `.`, bytes outside `[A-Za-z0-9_]` become `~` and two hex digits, and a class name and a case or property name are joined with `/`. `Order\Status` and `Order_Status` are the sorts `E_Order.Status` and `E_Order_Status`, and `A::B_C` and `A_B::C` the constructors `C_A/B_C` and `C_A_B/C`. A class is named by its declared name, whatever case the code writes it in, since PHP class names are case-insensitive: `Point` and `point` are one sort.

## Lists and shapes

A `list<T>` is a datatype with a length and an SMT array from `Int` to the element sort: `(declare-datatypes ((List_Int 0)) (((mk_List_Int (List_Int_len Int) (List_Int_items (Array Int Int))))))`. A PHP list has the keys `0..n-1`, so the array is only meaningful below the length, and the translation never reads a cell without proving that its index is below it. `count($l)` is the length, `$l[$i]` is `select` behind a `contracts.undefinedKey` obligation `0 <= i < len`, and `$l[] = $x` is a new version of the list with `len + 1` and a `store` at the old length. A list is a value: appending to a variable leaves any other variable that held the same list alone, which is PHP's copy-on-write.

The domain of an input list is an assumption with a quantifier: a length between 0 and 2^30 (the largest PHP array), at least 1 for a `non-empty-list`, and for every key below the length an element inside its declared range. On a returned list the same formula is a goal, checked as `contracts.returnType`. `in_array($x, $l, true)` is an `exists` over the keys below the length, `===` between two lists is the same length and a `forall` over the keys, and both are written with a pattern on the element so that the solver instantiates them where the list is read. A float element is compared with `fp.eq`, which is why `NAN` is never found and `-0.0` matches `0.0`.

An array shape is a record, like a data class: one constructor, one accessor per key, and the keys in a canonical order, since the order of the keys is not observable through any supported construct.

A list can be long, and Z3 picks lengths freely: a goal on `count()` alone came back with a counterexample of 28224 elements. A counterexample is meant to be read and replayed, so every check asks for **probe terms**, the length of each list that is reachable from the inputs and the result and its first ten elements, and Z3 echoes each probe in the model. When a refuted check has a list longer than ten elements, the extension runs that single check once more with every length bounded by ten, which is sound because that model satisfies everything the first one did. The shorter model is printed when it exists, and the long form `a list of 28224 elements starting with [...]` only otherwise.

## Unions and maps

A union is a datatype with one constructor per member, each holding the value of that member: `int|false` is `(U_3a9f04c1d2_0 (U_3a9f04c1d2_0_v Int)) (U_3a9f04c1d2_1)`, where the name is a hash of the members. `is_int($x)` is the tester of the constructor, and a value is read through its accessor only under that tester, so the translation never reads a member that the value does not hold. Narrowing is a view: inside `if (is_int($rate))` the variable is the payload of the int constructor, and in the other branch it is the union of the other members. `$int + $float` on a union is an `ite` over the pairs of members, with PHP's promotion: two ints add as ints behind the overflow check, any float turns the sum into a float.

A map is a datatype with a length and three arrays: the keys in insertion order (`Int` to key), the position of each key (key to `Int`, a negative number when the key is absent) and the value of each key. `$m[$k]` is the `select` on the values, behind a `contracts.undefinedKey` check that the position is not negative. A write to a new key stores the key at the old length and bumps it, a write to an existing key keeps its place, and `===` is the same length and the same key and value at each position, which is why the order matters, as in PHP. Strings are keys as they are, and an int key is read as its decimal string, so that one array of strings serves both kinds.

The two arrays that go from a key to a position cannot be quantified over all strings: Z3 answers `unknown` on that. The encoding asserts the other half of the bijection, that a present key sits at a position below the length where the key is stored, for each pair of a map and a key that the method mentions, plus the value's domain for an input map. Each instance is true of every real PHP array, so adding it cannot exclude a real execution, and a model can always be repaired outside the keys that the formula names. This is why the translation keeps a registry of the map and key terms it creates.

PHP converts a string key that looks like a decimal integer to the int, so a write with a key that can look like one would break the claim that the array has string keys. `php_int_like` is a regular expression of the prelude, generated for the exact PHP rule (`0`, `[1-9][0-9]*` up to `9223372036854775807`, the same with a `-` down to `-9223372036854775808`, nothing else), and a write whose key can satisfy it is the `contracts.intKey` obligation. `php_numeric` is the same for `is_numeric()`. Both are compared with PHP on a corpus of strings by `SemanticsTest`.

## Loops

A `foreach` over a list is **unrolled**. The list is translated once, under the path condition at the loop, into a constant that every iteration reads, so that writing the iterated variable in the body does not change what is iterated, as in PHP. Iteration `k` runs under `k < count($list)` and the paths before it, binds the key to `k` and the value to the element at `k`, and executes the body with the usual rules. The read of that element has no `contracts.undefinedKey` obligation, since the path condition already says that it exists.

A path leaves the loop in one of three ways: it finds that the list has no element `k`, it takes a `break`, or it completes iteration `N`, the last one that was unrolled. The state after the loop is the merge of these exits, with an `ite` on each one's path condition, which is the merge of an `if` extended to several states. A variable that one exit does not define is dropped, which is why reading a variable that only the body assigns is rejected after the loop. `continue` ends the iteration by merging into the next one, and `break n` and `continue n` are recorded in the frame of the loop that they target. A `return` or a `throw` in the body records `pc => result = value` or ends the path with its obligation, with a path condition that contains the iterations before it.

The unrolling is only exact for a list of at most `N` elements. That is what the path that completes iteration `N` is for: where it can be reached, it carries a `contracts.loopBound` obligation, `count($list) <= N`, checked in script order like every other obligation. **It is generated whether or not a `#[Requires]` gives `N`, and it is never assumed in place of being checked.** `N` is only a number chosen before translation, from the `#[Requires]` of the method or `contracts.loopUnroll`, and nothing in that choice adds an assertion. When `#[Requires('count($lines) <= 20')]` gives it, the obligation is proven at once, because the precondition says the same. Without a bound, it fails with a list of more than `N` elements, which is the diagnostic that says the proof does not cover the input. After a checked obligation, the later checks only see the paths where it holds, so they see the states on which the unrolled code is exact. This is the argument of [Safety obligations](#safety-obligations): a checked obligation is assumed afterwards, which is sound because a failing one already fails the method.

**A list without a bound** gets a second script, asked first, in which the loop is one arbitrary iteration. The position is a new constant `index`, and each variable that exists before the loop and that the body writes is a new constant of which only the domain of its type is asserted (an `int` in the `int` range, a list with a length that a PHP array can have, `keys` and `pos` that agree in a map). It holds the value from before the loop where `index = 0`. The body is executed once from there. After the loop, whether the list ended or a `break` left it, those variables are new constants again. Three rules keep it sound:

- What is known of the iteration is part of its path condition, `inside and 0 <= index < len`, and is never asserted on its own: asserted, it would exclude the calls with an empty list from every check of the method.
- `inside` is a free boolean, and the code after the loop runs under its negation, so the two never overlap. A `return` asserts `pc => result = value`, and two overlapping paths would exclude each other's values.
- The path that completes the iteration stops there. A model can therefore return nowhere, so every postcondition is checked as `returned => contract`, and the statement that called a method with such a loop goes on only where the call returned.

Every run of the method is one of the models, for any length: the iteration that returns, breaks, throws or fails a check is `index`, and the values its variables had are the constants. So `unsat` for every check is a proof for every list. The reverse is false: a model can start from values that no run reaches. This script is only ever read as "every check is proven" or as nothing. In the second case the unrolled script is asked, and gives the diagnostics and the counterexamples. The attempt can take a twelfth of `contracts.methodBudgetMs`, and a failed one is remembered in the cache like an undecided check. A variable that changes type in the body, such as `$out = []` that becomes a list, has the type found by translating the method again; a body that has no single type is left to the unrolling.

The checks of an iteration are copies of the checks of the body. They stay separate in the script, one per iteration, so that each is a small question, and the report merges them: one diagnostic per line of code, with the counterexample of the first iteration that fails.

`array_sum()` of a `list<int>` is a recursive definition, rendered once and only in a script that uses it:

```smt
(define-fun-rec sum_List_Int ((a (Array Int Int)) (n Int)) Int (ite (<= n 0) 0 (+ (sum_List_Int a (- n 1)) (select a (- n 1)))))
```

It is exact for a list of any length, so it needs no bound of its own. In the body, a `contracts.overflow` obligation states that every partial sum is an `int` (`forall j in 1..len`, with a pattern on the sum), because PHP switches to a float as soon as a partial sum leaves the range, even when a later element would bring it back. In a contract it has none, like `+`. For an input list whose elements have both bounds, the domain also carries `lo * n <= sum of the first n <= hi * n`, which is true by induction and which Z3 does not derive.

**The solver option.** A script with a loop or an `array_sum()` starts with `(set-option :combined_solver.solver2_timeout 1000)`. The scripts use `push` and `pop`, so Z3 runs its incremental solver, which gives up on some checks with quantifiers (the domain of a list) that its other solver settles in a tenth of a second. With the option, Z3 changes solver after one second on a check, or after a quarter of `timeoutMs` when that is shorter, and never before 100 ms. A check that is still `unknown` is asked again, in up to two steps. Both are the same question and only change how Z3 searches, and only `sat` and `unsat` are ever read, so neither changes what an answer means. Scripts of methods without a loop or an `array_sum()` are unchanged, and so are their cached answers.
**The retry without `push`.** The check is asked once more, alone, with the default options and the whole `timeoutMs`, in a script that holds the commands and the obligations that come before it and has no `push` or `pop`. A script that never pushes is answered by Z3's non-incremental solver, which decides some checks that the incremental one leaves `unknown`, and the option of the main script can lose a refutation that the other solver finds. The satisfiability of the assumptions (check 0) is retried the same way.
**The split by length.** A check that the retry leaves `unknown` is cut by the length of the list that drives the unrolling: the encoder keeps the length term and the bound of the outermost `foreach` loops, and the widest bound wins. The cases are a partition of the integers: one per length `0` to `N`, and one for every other length. A split has at most 12 cases, so above a bound of 10 the lengths `0` to `9` keep a case each, the lengths `10` to `N` share one, and the last case still holds every other length: a counterexample of a short list is still found by its own case, and a proof still needs every case, the shared one included, to be `unsat`. Each case is the script of the retry plus one assertion on the length, placed right after the commands. Every case runs in its own Z3 process, with `smt.arith.nl.horner=false` and two random seeds, because the time Z3 needs on a non-linear problem has a heavy tail. At most `contracts.parallelism` processes run at once (see [Configuration](getting-started.md#configuration)), every case gets its first seed before any gets its second, and the first `sat` ends the run and kills the others. The answers combine without any assumption on the length: `unsat` in every case is `unsat` for the check, a `sat` case is a model of the check, and a case that is `unknown`, killed or out of time leaves the check `unknown`, with the lengths that were not decided listed in the message. Check 0 is never split. A method with a bound above 10 whose check stays `unknown` can therefore spend up to `contracts.methodBudgetMs` on it, the cases being asked again at every run that has no cache to remember the undecided mark, as on a cold CI. A `sat` or `unsat` answer is stored in the proof cache under the script of the retry, an `unknown` never is.
## Time budgets and undecided checks

Only `sat` and `unsat` are verdicts. Everything else is `unknown`: a check Z3 gave up on, a check a budget cut, a check killed with its process, a check that an earlier run left undecided, and a check that was not tried.

Each method has a `MethodBudget`, started when the method reaches Z3, and a single `RunBudget` counts the Z3 time of the whole PHPStan process. Every Z3 process of the main run, the retry and the split gets the smaller of `timeoutMs` and what is left of the budget, and the split starts no new case after the deadline. The process is read to the millisecond: when the budget stops it, the answers printed so far are parsed and kept, and the checks after them become `unknown` with the reason `Budget`. `Z3 -T` is not used: it counts whole seconds and exits normally, so a cut would look like a finished run. A kill that the budget did not cause stays a solver failure, so no verdict is made from a killed process. The kill delay is the per-check limits plus a margin of 10 s, and never later than the budget. The script reaches Z3 through a file, never through a pipe: a disposable process has the file as its standard input, and the persistent process receives on its pipe only `(reset)`, the time limit, an `(include …)` of the file and an end marker. So the kill comes on time whatever the size of the script: Z3 reads a script only as fast as it answers its checks, and on Windows a write to a pipe blocks until it is read, so the deadline could not be looked at during that write.

A check that stays `unknown` after the retry and the split is stored as an undecided mark, apart from the proofs: `undecided-<key>.json` in `cacheDirectory`, keyed on the script, `timeoutMs`, `methodBudgetMs`, the identity of the Z3 build, the format and the version of the strategy. The key changes with any of them, so the mark of an earlier run no longer applies. The version of the strategy covers every method, whatever its bound: when a release changes it, the first run with a warm cache asks again for all the undecided checks once. Reading a proof never reads a mark, so a guess never replaces a proof. A check that was cut by a budget, or not tried because a budget ran out, is never marked: the next run then starts with a fresh budget, skips the marked checks, and spends its time on the later ones.

`contracts.costly` is computed from the structure of the encoded method, without a clock: the copies of the loop bodies and the divisions or modulos by a variable inside them. The threshold is 5 such operations, from measures of the split by length. The worst case in the messages is a bound from the number of checks and the limits, not a forecast.

## One proof per platform

`PHP_EOL`, `DIRECTORY_SEPARATOR`, `PATH_SEPARATOR`, `PHP_OS_FAMILY` and `PHP_SHLIB_SUFFIX` have a value for each system, so the system is an input of the whole translation and not a value inside it. A method is first translated for the first system of `contracts.platforms`. If that translation read none of these constants, directly or through a constant initializer, a called method or a PHPDoc type, the script is the same for every system, and the method is proven once, with the messages of any other method. If it read one, the method is translated again for each other system, with the values of that system. Systems whose scripts are identical share one question to Z3, so a script is solved once, and the answers are merged: a contract is proven when it is proven for every system, and a failure names the systems it fails on, prints the counterexample of each group, and says on which systems it is proven.

A precondition on the system, such as `#[Requires('PHP_OS_FAMILY !== "Darwin"')]`, is read before the method is translated for a system. Where it is false, no call can reach the method, so there is nothing to prove there and each verified caller has to show that it does not make the call on that system. Where no system satisfies the preconditions, the method reports it instead of proving nothing.

The groups of one method share its `methodBudgetMs`, in the order Linux, macOS, Windows. A group that the budget does not reach is `contracts.unknown` (`Not proven on Windows: ...`), never proven. The timing report writes one line per group with its systems, and `vendor/bin/phpstan dump-parameters` shows `contracts.platforms`.

Every result that the translation keeps from one method to the next, such as the value of a constant or the reading of a PHPDoc type, is stored with the system it was computed for when computing it read a value of a system, so the result of one system is never used for another. The test suite checks this by translating each method again in another order of the systems, and fails when the scripts differ (see [Testing](testing.md#the-platform-tests)).

The proof cache stores an answer by its script, so two systems with the same script share an entry, and the entry of Linux stays valid when macOS is turned back on. The result cache of PHPStan knows the systems of the run: changing `contracts.platforms` analyses the project again, so an error that only one system had does not stay in the cache, and a cached pass does not survive a system that was turned on. See [Constants that depend on the platform](writing-contracts.md#constants-that-depend-on-the-platform) for what a user sees.

## Constants, `self` and `$this`

None of these adds a theory. `self::` and `static::` are resolved to the declaring class before translation, `static::` only where late binding cannot change the target. The initializer of a class constant is evaluated by the extension, as PHP evaluates it, over a closed grammar whose every other construct is rejected, and its value, an int, float, string, bool, enum case or an array of them, becomes a literal in the script. PHPStan's own folding of the initializer is not used. A differential test compares the evaluator with the PHP binary on some thirteen thousand generated initializers, in four configurations (classes compiled first, operands loaded first so that PHP folds while compiling, another `precision`, OPcache). No symbol is declared for it. An initializer that reads a platform constant, such as `DIRECTORY_SEPARATOR . 'tmp'`, is evaluated once for each system (see [One proof per platform](#one-proof-per-platform)).

In an instance method of an enum or of a readonly data class, `$this` is declared as one more input, before the parameters, with the sort of the class and the domain of a parameter of that type. It is declared only when the method or its contracts use it, so other instance methods are encoded exactly as before. Its value cannot change during the call, which is why the contracts and the body read the same constant.

## Exceptions

A `throw` ends its path like a `return`, without a value. Its obligation is that its path condition implies `allowed(T)`, for the class `T` of the exception it builds. For `throw E::factory(...)`, `T` is the native return type of the factory, whose body is not read (`static` stands for the class that the call names), and a `#[Throws]` with a `when` condition on a subclass of a non-final `T` is rejected, since the object could be an instance of that subclass. Each `#[Throws(D::class, when: w)]` is an "if and only if", so `allowed(T)` is false when no declaration covers `T`, and otherwise the conjunction of `w` for every declaration whose `D` covers `T` (its class, a parent class or an interface) and of `!w` for every declaration with a condition whose `D` does not cover `T`: where that condition holds, a `D` has to be thrown instead. A declaration without a condition adds nothing to the conjunction. In a branch of `match`, `?:` or `??`, the value of the branch is a fresh constant that nothing constrains, and the statement that holds the expression removes the paths that threw from the path condition before going on. That is why a `throw` is only accepted where the expression is the whole value of the statement: nothing else is computed from the fresh constant.

When the method can throw, every `#[Ensures]` is checked as `returns => contract`, and each `#[Throws]` with a condition adds one check after them: that no path returns while the condition holds. Together with `allowed(T)`, that check makes each declaration exact: when its condition holds the method throws, and what it throws is a `D`.

## Calls

In a class without any instance property, `$this` has no term: it is not declared as an input, and `$this->helper()` is inlined with the dispatch checks of any call, the callee's `$this` being the same stateless value. Any other use of `$this` is rejected. The class is checked for instance properties through reflection, parents and traits included, so that a private property of a parent class counts.

A call to a method is inlined, wherever the method is declared. The arguments are translated in the caller, the body of the callee is executed symbolically from the path condition of the call, with its parameters bound to the arguments and `$this` to the receiver, and the value of the call is the `ite` of its `return` statements. The callee's `#[Requires]` become obligations of the caller under that path condition, reported as `contracts.requiresViolated`, and every safety obligation inside the callee is stated for these arguments and reported at the line of the call, with the chain of calls that leads to it.

The method is the one PHP would run. For `$x->m()`, the class of `$x` must be final or the method final or private, and a private `m()` declared by the calling class wins over an `m()` of the subclass that `$x` is an instance of, as in PHP. PHP resolves a property the same way, so `$x->p` in a class that declares a private `$p`, on an instance of a subclass with its own `$p`, is rejected rather than read from the subclass. For `static::m()`, a private method does not count, because PHP looks the name up in the called class. An `int` argument becomes a `float` only for a parameter whose native type is `float`, which is the only conversion PHP makes in both typing modes. Nothing about the callee is assumed, not even its `#[Ensures]`, so a wrong contract on the callee cannot make the caller's proof wrong.

The callee can be declared in another file, a scanned directory or a package of `vendor/`, because the proof does not stop at the file: every file it reads is declared to PHPStan, see [The result cache](#the-result-cache). A chain of more than 16 nested calls, or more than 256 translated bodies for one verified method, is rejected, so that the script stays small. A method that provides no body, such as `Enum::cases()`, is rejected with what to write instead.

A callee that throws is handled like a `throw` in the caller. Its body is translated with a child of the caller's throw policy: each `throw` is recorded as a path, with the path condition that reaches it, and checked against the `#[Throws]` declarations of the verified method, not those of the callee. The paths that threw are removed from the path condition of the statement that holds the call, so the value of the call is only used where the callee returned. As for a `throw` in a `match` arm, this is only possible where the call is the whole value of its statement, and the call is rejected anywhere else.

## The result cache

PHPStan re-analyses a file when it changes, and the files that depend on it only when something they can see changed: a signature, an attribute. Not the body of a method, a private constant, the body of a constructor, a private destructor or a method of a trait. A proof that translated one of those would stay green after the code changed. So the translation reads everything about classes, functions and constants through one recorder (`Lookups`), and the rule that reports declares to PHPStan, with `Scope::trackFileDependency()`, each file the proof read: the file of every callee and constructor, and of the class of each type it looked at together with its parents, interfaces and traits. A class, function or constant that did not exist is declared too, so that creating it re-analyses the file. The same holds for a file outside the analysed paths, in a scanned directory or in `vendor/`. What a memoised result read is stored with it and declared again each time it is used. This needs the `DependencyTracker` of PHPStan 2.3: on an earlier version, a proof that reads another file is reported as `contracts.unsupported` rather than risked.

The tests of the `cache` suite run PHPStan on a small project with a result cache, edit one file at a time and check the error that the other file reports. See [Testing](testing.md).

## The return type is a goal

After the body and the postconditions, one more check asks whether the returned value can leave the domain of the declared return type (a PHPDoc range, or the range of a property of a returned object). It runs after the `#[Ensures]` checks and is never assumed by them, so a bad value is first reported through the contract that states why it is bad, then as a violation of the type.

## Where the PHP semantics live

| PHP | SMT-LIB |
|---|---|
| `int` | `Int`, bounded by `[PHP_INT_MIN, PHP_INT_MAX]` by the obligations |
| `bool` | `Bool` |
| `float` | `Float64`, the IEEE 754 binary64 sort, with the rounding mode fixed to round-to-nearest-even. PHP's `===` is `fp.eq`, not SMT's `=`, so `NAN === NAN` is false and `0.0 === -0.0` is true. |
| `(float) $int` | `((_ to_fp 11 53) RNE (to_real x))` |
| `(int) $float` | `(sbv_to_int ((_ fp.to_sbv 64) RTZ x))`, truncating toward zero, behind a `contracts.invalidCast` check |
| `floor`, `ceil`, `sqrt`, `abs` | `fp.roundToIntegral RTN`, `fp.roundToIntegral RTP`, `fp.sqrt`, `fp.abs` |
| `string` | `String` over Z3's 8-bit alphabet (`:encoding ascii`): every character is in `0..255`, so that a character is a byte |
| string literal | the same bytes, written with `\u{..}` escapes for anything that is not printable ASCII |
| `strlen`, `.`, `str_starts_with`, `str_ends_with`, `str_contains` | `str.len`, `str.++`, `str.prefixof`, `str.suffixof`, `str.contains` |
| `trim` | `t` in `s = before ++ t ++ after`, where `before` and `after` hold only stripped characters and `t` neither starts nor ends with one |
| an int in `.`, in an interpolation, or in `(string)` | `php_int_to_string`: `str.from_int`, with a `-` in front for a negative value |
| enum | an algebraic datatype with one constructor per case |
| `list<T>` | a datatype with a length and an `(Array Int T)`, with a quantified domain for the range of the elements |
| `count($l)` | the length field |
| `$l[$i]` | `select` on the items, behind a `contracts.undefinedKey` check `0 <= i < len` |
| `$l[] = $x`, `[...$l, $x]`, `[a, b]` | `store` at the old length with `len + 1`; a literal is a chain of `store` |
| `in_array($x, $l, true)` | an `exists` over the keys below the length, with `===` (`fp.eq` for floats) |
| `$a === $b` on two lists | the same length and a `forall` over the keys below it |
| `foreach ($l as $i => $x)` | the body once per iteration, under `k < len`, with `$i := k` and `$x := (select items k)`, and a `contracts.loopBound` obligation `len <= N`; without a bound, first the body once, under `inside and 0 <= index < len` |
| `array_sum($l)` on a `list<int>` | `sum_List_Int items len`, with an overflow obligation on every partial sum in the body |
| `array{net: int, vat: int}`, `$s['net']` | a datatype with one accessor per key, and the accessor |
| `int\|float`, `float\|string`, `int\|false` | a datatype with one constructor per member, see [Unions and maps](#unions-and-maps) |
| `is_int($x)`, `$x === false`, `$x instanceof Kg` | the tester of the constructor of that member |
| `$a + $b` on `int\|float` | an `ite` over the members: ints add as ints behind the overflow check, a float on either side makes a float |
| `array<string, V>`, `array<int, V>` | a datatype with a length, the keys in insertion order, the position of each key and the value of each key |
| `count($m)` | the length field |
| `$m[$k]` | `select` on the values, behind a `contracts.undefinedKey` check that the position of `$k` is not negative |
| `$m[$k] = $v` | a new key is stored at the old length with `len + 1`, an existing key keeps its position and gets the new value |
| `in_array($x, $m, true)`, `$a === $b` on two maps | an `exists` over the positions, and the same length with the same key and value at each position |
| `php_int_like($k)` | a regular expression for the strings that PHP stores as an int key, behind `contracts.intKey` |
| `$enum->value`, `$enum->name` | functions defined by `ite` over the constructors |
| `Enum::from($v)`, `Enum::tryFrom($v)` | an `ite` over the backing values, with a `contracts.invalidEnumValue` check for `from()`, and a nullable result for `tryFrom()` |
| `?T` | a datatype `(none \| some T)` |
| readonly data class | a datatype with one constructor and one accessor per property |
| `intdiv($a, $b)` | `php_intdiv`: truncates toward zero, unlike SMT's `div` |
| `(int) ceil($a / $b)`, `(int) floor($a / $b)` | `php_ceildiv`, `php_floordiv`: the exact quotient rounded up or down, behind a `contracts.inexactQuotient` check |
| `$a % $b` | `php_mod`: the sign follows the dividend, unlike SMT's `mod` |
| `match` | a chain of `ite` plus an exhaustiveness obligation |
| `min($a, $b)`, `max($a, $b)`, `abs($a)` on ints | `ite` |

The translation of the PHP semantics is compared with PHP itself by `tests/Solver/SemanticsTest.php`, bit for bit: `php_intdiv` and `php_mod` on pairs of operands with every combination of signs, the floating-point operations on random bit patterns and on the awkward values (`NAN`, the infinities, both zeros, the smallest subnormal, `PHP_FLOAT_MAX`, integers beyond 2^53), the conversions between `int` and `float`, and the string operations on strings with NUL bytes and non-ASCII bytes. See [Testing](testing.md).

## What runs where

Z3 is reached by two paths.

- **The persistent process, the default** (`contracts.persistentSolver: true`). Each PHPStan worker starts one `z3 -in -smt2` the first time it needs one and keeps it for the run. A script goes through a file: the worker writes it, then sends `(reset)`, the time limit of the checks, an `(include …)` of the file and an end marker, and reads the answers from the output file until the marker. A process that fails, that a budget kills, or that follows a script that sets a global option that `(reset)` does not undo (`:combined_solver.solver2_timeout` is put back without a restart) is replaced by a new one, never reused. See [Time budgets and undecided checks](#time-budgets-and-undecided-checks).
- **A disposable process.** One process for each script, started directly with `proc_open` and files for its input and output. It is what `persistentSolver: false` gives, and what the cases of the split by length always use (see [Loops](#loops)), several at once, so that the first `sat` can end the others.

Both paths read the same scripts and the same answers, and only `sat` and `unsat` are verdicts.

The costs below were measured on 19 November 2026, on the reference machine (Windows, PHP 8.5, Z3 5.4.1), when every script started its own process through Symfony's Process component. They show where the time went then, not what a run costs now: the persistent process, which removes the start-up cost of the second row for every method after the first of a worker, was not measured again.

| Step | Cost, one process per script, 19 November 2026 |
|---|---|
| Parse contracts, translate to SMT-LIB, render the script | about 0.7 ms per method on average, 5 ms for the first one while classes load |
| Start Z3 and run the checks | about 210 to 240 ms per method for `int`, `bool`, string, enum, nullable and data class methods |
| The same, for a method that does floating-point arithmetic | 0.2 to 4.7 seconds, depending on the operations |
| For comparison: `z3` run directly on the generated scripts | about 50 to 66 ms; a trivial script takes 62 ms |

In that measurement the solver process dominated, and most of it was start-up rather than proving. Keeping the process alive between methods removes that start-up, and does not change the time of the checks that Z3 has to search: methods that Z3 cannot decide still wait for the full `timeoutMs`.

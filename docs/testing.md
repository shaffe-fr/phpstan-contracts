# Testing

A verifier that is wrong is worse than no verifier: a false proof gives confidence that nothing justifies. The test suite exists to make that unlikely, and each part of it answers one question.

## Running it

```bash
composer install
php bin/phpstan-contracts-install-z3   # most tests run the solver
composer analyse                    # the package, and its tests, analysed with its own extension
composer test                       # everything except the examples, about 3 minutes on Linux and 10 on Windows
composer test:parallel              # the same tests, split over one process per CPU thread
composer test:examples              # what the prover says about each example, about two minutes with a cold cache and one minute with a warm one
```

Z3 is looked up like the extension does: the per-user cache (see [Install Z3](getting-started.md#install-z3)), then the legacy `.z3/` inside the package, then `PATH`. Tests that need Z3 skip themselves when it is not installed. Set `CONTRACTS_REQUIRE_Z3=1` to make them fail instead, which is what the CI does, so that a missing solver can never look like a green run.

## What each suite checks

| Suite | Needs Z3 | Question it answers |
|---|---|---|
| `unit` | no | Do the term constructors, the S-expression reader, the value formatter, the script renderer, the domain builder, the encoding and the contract reader behave exactly as specified? |
| `solver` | yes | Does Z3 give, for each float, string and conversion operation, **the same answer as PHP**? Is every answer of Z3 read correctly, including an unknown one? |
| `rule` | yes | For each supported construct, does the real rule, wired by the real `extension.neon`, prove what is true, refute what is false, and reject what is outside the subset with the right message? |
| `docs` | no | Is every line of code quoted in the documentation still in `examples/`, does every link and anchor resolve, and is every diagnostic identifier documented? |
| `examples` | yes | Does each example come out as the documentation says: proven, refuted, or rejected? |
| `cache` | yes | Is a proof that read another file redone when that file changes? Each case runs PHPStan with a result cache on a small project, edits one file (the body of a callee, a private constant, a constructor, a destructor in a parent, a trait, an enum case, a callee in a scanned directory, a class that a name in a contract string now resolves to) and checks the error that the other file reports. |

## The package verifies itself

`phpstan.src.neon` includes the extension, so `composer analyse` runs the package on its own code. Two things are proven that way, and each replaced example-based tests.

**The time limit of a Z3 run.** `Z3Runner` kills the solver after a delay. If that delay came before the solver's own per-check timeouts, a slow but honest `unknown` would be reported as a solver failure. The formula is a pure function over ints, so it carries a contract:

```php
/**
 * @param int<1, 86400000> $perCheckMs at most a day
 * @param int<1, 100000> $checkCount
 */
#[Ensures('$result >= 10')]
#[Ensures('$result * 1000 >= $perCheckMs * $checkCount + 10000')]
#[Ensures('$result * 1000 < $perCheckMs * $checkCount + 11000')]
public static function processSeconds(int $perCheckMs, int $checkCount): int
{
    return intdiv($perCheckMs * $checkCount + 999, 1000) + 10;
}
```

Replacing the ceiling by a floor, the classic mistake, is reported at once:

```
TimeLimits.php:25: Postcondition #[Ensures('$result * 1000 >= $perCheckMs * $checkCount + 10000')] can be violated.
Counterexample: $perCheckMs = 1, $checkCount = 1 => $result = 10 (return at line 29).
```

Removing the `PHPDoc` ranges is reported as an overflow, which is why `Z3Runner` now checks its arguments and refuses a timeout that is not between 1 ms and a day.

**The laws of PHP's integer division.** `intdiv()` and `%` are translated to SMT definitions that differ from SMT's own `div` and `mod`. Instead of comparing them with PHP on a sample of pairs, the package proves four laws for every pair of ints:

```php
/**
 * The four laws that define truncated division, for every pair of ints. Only one
 * (quotient, remainder) pair satisfies all four, so proving them for `intdiv()`
 * and `%` proves that the translation of both is PHP's.
 */
#[Requires('$b !== 0 && ($a !== PHP_INT_MIN || $b !== -1)')]
#[Ensures('intdiv($a, $b) * $b + $a % $b === $a')]
#[Ensures('abs($a % $b) < abs($b)')]
#[Ensures('$a % $b === 0 || ($a % $b < 0) === ($a < 0)')]
#[Ensures('abs(intdiv($a, $b) * $b) <= abs($a)')]
public static function divisionAndModuloObeyTheLawsOfTruncatedDivision(int $a, int $b): bool
{
    return true;
}
```

Because those laws single out one quotient and one remainder, the proof shows that the translation is PHP's **provided PHP obeys them**. That premise is about PHP and not about the package, so it is checked on PHP itself, without the solver, by `tests/Unit/PhpIntegerDivisionTest.php`. The proof catches what a sample can miss: with the rounding of `div` instead of truncation, it reports `$a = -9223372036854775807, $b = 2`, at the edge of the range.

### Why not more

Of all the methods of `src/`, one has only scalar parameters and a scalar result: a private helper that tests for a space in a string. The package is a compiler. Its code builds strings, arrays and objects, which is what the verified subset leaves out: no arrays with mixed keys, no loop except a `foreach` over a bounded list, a handful of string functions, no bitwise operators. So most of the tests stay, for a reason that depends on what they check:

| Tests | Could a contract replace them? |
|---|---|
| Term rendering (`SmtTest`), S-expressions, value formatting, script layout | No. The result is a string or a list assembled with `sprintf`, `implode` and regular expressions. |
| Encoding, domains, contract reader | No. They manipulate objects and arrays. |
| The semantics of floats, strings and conversions (`SemanticsTest`) | **No, by design.** See below. |
| Division and modulo of ints | **Yes, and replaced** by the proof above. |
| The rule over fixtures and examples | No: they are the proofs' own acceptance tests. |

The semantics tests have to stay because verifying the translator with the translator is circular. A contract is proven relative to the model of PHP that the translator embeds. If that model of floats were wrong, the package would "prove" things about itself on a wrong foundation and report nothing. The only independent reference is PHP's actual behaviour, which is why the tests compare the model with PHP bit for bit. The integer division is the exception, and only because four laws leave a single answer, so that the comparison with PHP shrinks to checking the laws.

Two things would let more tests be replaced. Contract-based calls, the first item of the [roadmap](limits-and-roadmap.md#roadmap), would let a method be proven in terms of the contracts of the methods it calls, which recursion and large call graphs need. Bitwise operators, which are not on the roadmap, would allow proving that `Smt::floatLiteral` takes a float apart and `ValueFormatter` puts it back together without loss. Neither is a commitment.

## The semantics tests

`tests/Solver/SemanticsTest.php` is the most important file for trust. The prover reasons about SMT-LIB terms, so the proofs are only worth something if those terms mean what PHP means. For each operation, the test computes the result in PHP, asks Z3 to evaluate the term that the translator emits, and requires the **same bit pattern**:

- The conversions below, and the operations on floats and strings. Integer division is handled differently, see [The package verifies itself](#the-package-verifies-itself).
- Float `+ - * /`, negation, `abs`, `sqrt`, `floor`, `ceil`, the comparisons, on random bit patterns and on `NAN`, both infinities, both zeros, the smallest subnormal and `PHP_FLOAT_MAX`.
- `NAN === NAN` and `0.0 === -0.0`, which differ from SMT's structural equality, and are the reason the translator never uses `=` for `===`.
- `int` to `float` conversion, which rounds for integers beyond 2^53, and `(int)` of a float, which truncates.
- Every one of the 256 byte values as a one-character string, and `strlen`, prefix, suffix, containment and concatenation on strings with NUL bytes and non-ASCII bytes.
- `int` to `string` conversion, on both ends of the `int` range and on random values.
- Lists, against PHP arrays built from the same random values (ints at both ends of the range, strings with NUL and non-ASCII bytes, floats with `NAN`, both zeros and infinities, nullables, empty lists): `count()`, `$list[$k]` and `$list[] = $x` followed by a read of every key, the copy that an append leaves alone, `isset()` and `??` on elements that hold `null`, `[...$a, ...$b]`, `in_array()` strict and loose, and `===` between two lists. The quantified terms are not reduced by `simplify`, so each expectation is checked as a negated assertion that must be `unsat`.
- Array shapes, field reads against the PHP array that the literal builds.
- The conversion of a string key to an int (`php_int_like`), against `array_keys([$key => 1])` on the strings that PHP treats differently: `'1'`, `'01'`, `'-0'`, `'-1'`, the int64 boundaries, `'9223372036854775808'`, every string that differs from an int64 boundary by one digit, and a corpus of strings. A second test checks that an int key and a string key never share the string the model gives them.
- `is_numeric()` (`php_numeric`), against PHP's on whitespace, signs, `.5`, `5.`, exponents, hexadecimal, empty and NUL strings.
- Unions: the testers and `===` of every member, the narrowed views, and the lifted `+ - * <` and unary operations on `int|float` pairs at both ends of the range, with `NAN` and both zeros, bit for bit.
- Maps, against PHP arrays built from the same random operations: reads, writes that add or overwrite a key, the order of the keys, `count()`, `in_array()` and `===`, which is false when only the order differs.
- `array_sum()` of a `list<int>`, against PHP's, on fixed lists (empty, negatives, `[PHP_INT_MAX, 0]`, `[PHP_INT_MIN, -1]`) and on seeded random ones, and the overflow check on the partial sums: `[PHP_INT_MAX, 1, -1]` is a float in PHP although its total fits, so the check must fail for it. The range lemma that bounds the sum of the first `n` elements of a bounded list is compared with PHP on random bounded lists too.

The random values come from a fixed seed, so a failure is reproducible.

## The rule tests

Each file in `tests/Fixtures` is a class whose methods are small programs, and each test states the expected outcome of **every method**. An empty list means "proven". Otherwise the entry is a diagnostic identifier, optionally followed by a fragment of its message:

```php
'postconditionViolated' => ['contracts.ensuresViolated: Postcondition #[Ensures(\'$result > 50\')] can be violated'],
'additionOverflows' => ['contracts.overflow: `$a + $b`'],
'sum' => [],
```

Expectations are per method, not per line, so editing a fixture does not break the others. A method without an expectation, or an expectation without a method, fails the test: nothing in a fixture is left unchecked.

To add a case, add a method to the fixture of the right feature, add its line to the matching test, and run `vendor/bin/phpunit --filter <TestName>`.

The rule tests also cover the failure paths that the examples do not: an invalid contract, a variable that is not defined, a precondition that contradicts itself, an unsupported statement, and a question that Z3 cannot settle within its timeout, which must be reported as `contracts.unknown` and never as a pass, including the satisfiability of the preconditions themselves.

Each fixture that guards a past false proof runs the construct that was proven wrongly, and the test states the rejection or the refutation that PHP's behaviour calls for: a `match (true)` arm with several conditions, two classes whose names differ only by `\` and `_`, a PHPDoc-only `float`, a `yield` in dead code, a `#[\Deprecated]` constant, case or constructor, a constant that turns a float into a string, a property that may be uninitialized, a constructor that is private or comes with a destructor, and a contract on an interface method or a property hook.

**Loops are compared with PHP as well.** `tests/Fixtures/ForeachSemantics.php` holds proven methods whose `#[Ensures]` pin the result down exactly: writing the list that the loop iterates (`$work = [...$items]; foreach ($work as $x) { $work[] = 2 * $x; }`), reassigning it with `$work = []` in the body, the key and the value after the loop, `break` and `continue`, and the empty list. The rule test proves them, and `tests/Solver/LoopSemanticsTest.php` runs the same methods in PHP on seeded random lists, the empty one included, and evaluates their `#[Ensures]` in PHP. A translation that iterated the modified list would fail one of the two. The bound has its own tests: `tests/Unit/Translate/LoopBoundsTest.php` covers every form of `#[Requires]` that gives one, the smallest and largest rules, the budget and the configuration limits, and the rule tests check that a list longer than the bound is reported as `contracts.loopBound` and never accepted.

## The platform tests

The constants that depend on the system are proven once for each system, so the tests have to give the same answer on every machine that runs them. Three things make that so.

- **The expectations never read the system that runs the tests.** `PlatformRuleTest` and the tests that run the same fixtures under another `contracts.platforms` (`PlatformWithoutMacosRuleTest`, `PlatformLinuxOnlyRuleTest`, ...) expect messages that name the systems from the configuration and use the values of the extension's table (`PlatformConstants`). A fixture never holds a line break inside a string, because Git can check it out as `\n` or as `\r\n`: it writes the escape.
- **The independence check.** Every rule test runs with `contracts.checkPlatformIndependence: true` (set by `tests/config/platform-checks.neon`). It is a parameter for the tests of this repository, and it is not in the table of [Getting started](getting-started.md#configuration). Each verified method is translated again with fresh memos, and the scripts must be the same: under the other systems for a method that read no platform value, and in another order of the systems for one that did. A difference means that the result of one system leaked into another, and the test fails with an internal error. `MemoDisciplineTest` checks the other half: a service of the translation may keep a result only through `Lookups::remember()`, which keys it by system.
- **The tables are checked against the real PHP.** `PlatformConstantsTest` compares, on each CI job, the column of the job's own system with the constants of the PHP that runs the job, so each cell of the table is checked on the job of its system. `BuiltinConstantKindsTest` compares every entry of the generated table of constant kinds with the PHP that runs the test. `HostNumbersTest` covers the 32-bit and non-IEEE cases that no job can run. `PhpStanPlatformTypesTest` checks that PHPStan's reading of each of the five constants contains the value of every system, which the check of PHPDoc types relies on. `NoHostPlatformConstantsTest` fails when the translation reads `PHP_EOL`, `PHP_OS_FAMILY` or the like of the machine it runs on. The differential test computes the constants of the three systems on every job, and compares those of the job's own system with its PHP binary.

The `cache` suite changes `contracts.platforms` on a project and checks that an error that only one system had is gone and that a rerun with no change restores the result cache, and `PlatformIgnoreTest` runs PHPStan's own ignores against an error that only macOS has, which is the evidence for [what an ignore can and cannot do](writing-contracts.md#can-i-ignore-a-failure-on-one-system).

## Counterexamples are replayed

`tests/Rule/CounterexampleReplayTest.php` takes the methods that the prover refutes, reads the values out of each message, **runs the method in PHP with them**, and checks two things:

1. PHP returns exactly the `$result` that the message announces.
2. The contract is false in PHP for those values.

The other diagnostics with a counterexample are replayed too. An overflow must make PHP throw a `TypeError`, since the result of an `int` method becomes a float. A `throw` that no `#[Throws]` allows must make PHP throw an exception that the declarations, evaluated in PHP, do not allow. A broken `#[Throws]` must see PHP return the announced value although its condition holds. A broken precondition of a called method is evaluated on the reported inputs, which the fixture passes to the callee under the same names. A diagnostic of a loop is replayed with the list that it prints, and its message names the iteration: a refuted sum, a split that loses a cent, a `break` one element too early, an early `return` of the wrong element, a filter whose result leaves its element range, an overflow in an accumulation or in `array_sum()`, a read of `$list[$i + 1]` in the body, and a `throw` in the second iteration. The one exception is `contracts.loopBound`: the PHP method runs fine on that list, and the diagnostic says what the proof does not cover, so the replay excludes it by identifier. A `contracts.undefinedKey` is replayed under an error handler that turns `E_WARNING` into an exception: PHP must raise `Undefined array key` on the reported list and index. The replay runs on the counterexample that is printed, so a list longer than ten elements, which the prover first tries to shorten, would fail the replay instead of passing unnoticed.

The loop, list, map and union examples (`DiscountSplit`, `ProportionalSplit`, `OrderTotals`, `OrderLines`, `VatSplit`, `UnitConversion`, `ExchangeRate`, `ShippingRates`) are replayed the same way, whichever counterexample the solver prints. Their exact values are not pinned by the examples test, because another valid model may come out on another platform.

This is the check that matters most to a user: a counterexample that does not reproduce would send them after a bug that does not exist. The replay covers integers, floats (including `NAN`), strings (including non-ASCII bytes and strings built from ints), booleans, nullable values and enums, lists, array shapes, maps with their key order, and unions with the member that the literal shows (`1` against `1.0`), parsed from the printed literal without `eval` and compared with the `NAN` rule, and a `contracts.intKey` by running the method and checking that the array it returns has an int key, `in_array()`, calls to methods of the same file, and calls an enum instance method on the case that the message gives as `$this`.

## Does the suite catch bugs?

It was checked by injecting bugs into the code and running the tests. These ten were each caught:

| Injected bug | Caught by |
|---|---|
| `===` on floats compiled to structural equality | `solver` |
| overflow obligations removed | `rule` |
| `intdiv` rounding toward minus infinity | `solver` |
| a path condition dropped from an obligation | `solver` |
| the `then` value kept at every `if` merge | `rule` |
| PHPDoc ranges of parameters not assumed | `rule` |
| a null check that never narrows | `rule` |
| strings no longer escaped as bytes | `solver` |
| an `unknown` answer read as a proof | `solver` |
| a checked obligation no longer assumed afterwards | `solver` |

That is a sample, not a measurement of coverage.

## Trying another Z3 version

The tests run against the pinned version and do not measure time, so they do not say whether a newer Z3 does as well. `tools/compare-z3.php` does:

```bash
php bin/phpstan-contracts-install-z3
php tools/compare-z3.php path/to/the/new/z3
```

It captures every script that analysing `examples/` and `tests/Fixtures/` sends to the solver, then asks both binaries each one, one process at a time. It reports the checks each decides, the contradictions, the checks lost and gained (asked three more times before they count), and the times. It exits with 1 when the new binary contradicts the pinned one or stably loses a check. A full run takes about half an hour on an old laptop; `--scripts=<dir>` asks scripts captured earlier again, and `--limit=<n>` only the first ones.

Times only mean something on a machine that does nothing else. A fixed question is timed throughout the run, and the report warns when its speed varied. Each script is asked with the incremental script of the main run: the retries of an undecided check are not replayed, so a lost check is a lead to follow, not yet a lost proof.

Before upgrading the pin, check also that the new Linux builds run on the oldest supported distribution: the file name says which glibc they need.

## What is not covered

- **The installer.** `tests/Unit/Solver/Z3InstallerTest.php` covers where Z3 is installed and searched (cache location per OS, environment variables, legacy fallback), with injected environments and temporary directories only: the installer tests never touch the real user cache. The download, the checksum, the extraction and the first start have no unit test, but every CI job runs the installer before the suite, so the download, the checksum, the extraction and the first start are exercised on Linux x64, Windows x64 and macOS arm64. The Linux arm64, Windows arm64 and macOS x64 archives are pinned but never installed by the CI.
- **Other Z3 versions.** The tests run against the version that the installer provides. A different version may print counterexample values differently, which is why the rule tests match identifiers and message fragments and not whole messages.
- **Every PHP version on every OS.** The CI runs the whole suite on Linux with PHP 8.3, 8.4 and 8.5, and on Windows and macOS (arm64) with PHP 8.5 only. The suite is developed on Windows.
- **Performance.** The tests check answers, not times. Only the timeout path is exercised.
- **Systems other than the machine's own.** A run on Linux checks the Linux column of the table of platform constants against PHP, and no more. The columns of macOS and Windows are checked by the CI jobs of those systems. Systems that the CI does not run (the BSD systems, Solaris) are not modelled.

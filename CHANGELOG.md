# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project follows [Semantic Versioning](https://semver.org/). While the version is `0.x`, a minor release can change the contract language or the reported identifiers.

## [0.1.0] - 2026-12-25

First public release. It needs PHP 8.3 or later and PHPStan 2.3.6 or later.

### Added

**Contracts**

- `#[Requires]`, `#[Ensures]`, `#[Throws]` and `#[Pure]`. A contract is a PHP expression in an attribute, proven by the Z3 SMT solver for every input of the declared domain, or refuted with a counterexample (the inputs, the result and the `return` that produced it). Every counterexample is replayed in PHP.
- Quantifiers and counts over every key of a list in contracts, and calls to methods in `#[Requires]`, `#[Ensures]` and the condition of a `#[Throws]`, translated from the body of the method.
- Automatic safety obligations on every verified method: integer overflow, division by zero, unhandled `match`, invalid `Enum::from()` value, unrepresentable `(int)` cast, missing `return`, read of a missing list or map key.
- A check that Z3 cannot settle is reported as `contracts.unknown` and never counts as a pass. A construct outside the verified subset is reported as `contracts.unsupported` with the reason.

**Verified subset**

- Types: `int`, `bool`, `float` (exact IEEE 754), `string`, enums, nullable values, readonly data classes, `list<T>`, list shapes, array shapes with string keys, ordered maps, `object{...}` rows as read-only records, unions of several types, and and dates, which the proof knows only as null or not and as before or after another date (`<`, `<=`, `>`, `>=`, `==`, `!=`).
- Statements and expressions: `if`/`elseif`/`else`, `match`, early returns, local variables, `++` and `--`, class constants and `self::`, `in_array()`, `array_sum()` over `list<int>`, `round()` for PHP 8.3, 8.4 and 8.5 (also over a quotient of ints), `trim()`, constant arrays read as lookup tables, a variable that starts as `null`, and an `int` used as a condition.
- `foreach` over lists and maps, with `break` and `continue`. A loop whose contract does not depend on what earlier iterations computed is proven for a list of any length. Any other is unrolled up to a bound taken from a `#[Requires]` or from `contracts.loopUnroll`, and `contracts.loopBound` reports a list that can be longer than the bound.
- Calls and `new` across files, translated from the callee's body, with a check of the callee's `#[Requires]` from verified code. Same-file calls, static factories that build a thrown exception, and `$this` in stateless classes are accepted.
- Constants evaluated with the extension's own model of PHP, and platform constants (`PHP_OS_FAMILY`, `DIRECTORY_SEPARATOR`, ...) read in method bodies and contracts. A method is proven once per group of platforms that share a script, for the systems listed in `contracts.platforms` (Linux, macOS and Windows).

**Solver and cache**

- Per-check and per-method time limits (`contracts.timeoutMs`, `contracts.methodBudgetMs`) and a run budget (`contracts.runBudgetMs`), with a warning on methods likely to leave checks undecided.
- Undecided checks are retried alone, then split by the length of the iterated list (`contracts.parallelism`).
- Proofs and the marks of undecided checks are kept on disk between runs. Every file a proof read is declared to PHPStan's result cache, so a change in another file re-analyses the caller.
- Opt-in persistent Z3 process per PHPStan worker.
- `vendor/bin/phpstan-contracts-install-z3` installs the official Z3 build into a shared per-user cache after checking pinned SHA-256 hashes.

**Documentation and tests**

- Documentation in `docs/` and runnable examples in `examples/`, including real-world cases with their broken variants.
- The translation of PHP semantics and of constants is compared with PHP itself. CI runs on Linux, Windows and macOS with PHP 8.3 to 8.5, and with the lowest PHPStan that `composer.json` allows.

### Known limits

- A call from code that is not verified is not checked against the callee's `#[Requires]`.
- Only `foreach` over a list or a map is a loop, and a loop that accumulates is proven up to a bound, not for any length: `while`, `for` and `do` are rejected, and so are recursion, `try`/`catch`, closures and the array functions that take one, calls through an interface, and mutable objects.
- Contracts on interfaces, abstract methods and property hooks are rejected.
- Floating-point multiplication of two variables can be too slow to decide. The outcome of a timeout depends on the speed of the machine.
- FreeBSD, the other BSD systems and Solaris are not modelled, and PHP must be a 64-bit build.

See [Limits and roadmap](docs/limits-and-roadmap.md).

[0.1.0]: https://github.com/shaffe-fr/phpstan-contracts/releases/tag/v0.1.0

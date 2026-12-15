# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project follows [Semantic Versioning](https://semver.org/). While the version is `0.x`, a minor release can change the contract language or the reported identifiers.

## [0.1.0] - 2026-12-15

First public release.

### Added

- `#[Requires]` and `#[Ensures]` attributes, proven with the Z3 SMT solver for every input of the declared domain, or refuted with a counterexample (parameter values, result and the `return` that produced it).
- Verified subset: `int`, `bool`, `float` (exact IEEE 754), `string`, enums, nullable values, readonly data classes, `list<T>` and array shapes, with `if`/`elseif`/`else`, `match`, early returns, local variables, class constants and `foreach` over a list proven up to a stated bound.
- Automatic safety obligations on every verified method: integer overflow, division by zero, `UnhandledMatchError`, missing list keys and missing `return`.
- Verification of calls and `new` across files, translated from the callee's body, with the proof redone when a file it read changes (PHPStan 2.3 dependency tracking).
- `#[Requires]` of a callee checked from verified callers (`contracts.requiresViolated`).
- Cache of proofs and of undecided checks, with a time limit per check and per method; `contracts.unknown` is never treated as a pass.
- Opt-in persistent Z3 process per PHPStan worker.
- `vendor/bin/phpstan-contracts-install-z3`, which installs the official Z3 build into a per-user cache after checking pinned SHA-256 hashes.
- Documentation in `docs/` and runnable examples in `examples/`, tested in CI on Linux, Windows and macOS with PHP 8.3 to 8.5.

### Known limits

- Calls from code that is not verified are not checked against a callee's `#[Requires]`.
- No `while`, `for`, `do`, recursion, `try`/`catch`, closures, union types or mutable objects.

See [Limits and roadmap](docs/limits-and-roadmap.md).

[0.1.0]: https://github.com/shaffe-fr/phpstan-contracts/releases/tag/v0.1.0

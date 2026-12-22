# phpstan-contracts

**Write down what a method must guarantee. PHPStan then checks it for every possible input, not only the few your tests try.**

phpstan-contracts is a PHPStan extension. You write a rule above a method, as a PHP attribute. When PHPStan runs, the extension either proves that no input can break the rule, or reports an input that does.

[![CI](https://github.com/shaffe-fr/phpstan-contracts/actions/workflows/ci.yml/badge.svg)](https://github.com/shaffe-fr/phpstan-contracts/actions/workflows/ci.yml)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4)
![PHPStan 2.3.6+](https://img.shields.io/badge/PHPStan-2.3.6%2B-4e8cae)
[![License: MIT](https://img.shields.io/badge/license-MIT-green)](LICENSE)

## The problem

PHPStan checks types: it knows that this method returns an `int`. It cannot know that the `int` is wrong.

This method counts the pages of a listing (from [`examples/RealWorld/Pagination.php`](examples/RealWorld/Pagination.php)). The PHPDoc ranges `int<0, 100000000>` and `int<1, 1000>` are the values the method accepts.

```php
/**
 * @param int<0, 100000000> $totalItems
 * @param int<1, 1000> $perPage
 */
public static function pageCountBroken(int $totalItems, int $perPage): int
{
    return intdiv($totalItems, $perPage) + 1;
}
```

PHPStan at level 8 reports nothing, and a test with 25 items at 10 per page gets 3 pages, which is right. But 20 items at 10 per page also give 3 pages, and the third one is empty. The bug only shows when the number of items is an exact multiple of the page size, so a test finds it only if someone thought of that case.

## Before: state the rule, get the bug

A **contract** is a rule about a method, written as a PHP expression in an attribute. `#[Ensures]` states a **postcondition**: something that must be true every time the method returns. In it, `$result` is the returned value.

"The last page is never empty" means that the pages before the last one hold fewer items than the total:

```php
use PhpstanContracts\Attribute\Ensures;

/**
 * @param int<0, 100000000> $totalItems
 * @param int<1, 1000> $perPage
 */
#[Ensures('$totalItems === 0 || ($result - 1) * $perPage < $totalItems')]
public static function pageCountBroken(int $totalItems, int $perPage): int
{
    return intdiv($totalItems, $perPage) + 1;
}
```

`vendor/bin/phpstan analyse` now reports:

```
Pagination.php:33: Postcondition #[Ensures('$totalItems === 0 || ($result - 1) * $perPage < $totalItems')] can be violated.
Counterexample: $totalItems = 100000000, $perPage = 1000 => $result = 100001 (return at line 36).
```

A **counterexample** is a concrete input that breaks the rule. Here, 100,000,000 items at 1,000 per page need 100,000 pages, and the method returns 100,001. Nobody wrote this test case: the extension found it. Another run may print another input that breaks the rule in the same way.

## After: fix the code, get a proof

```php
/**
 * @param int<0, 100000000> $totalItems
 * @param int<1, 1000> $perPage
 */
#[Ensures('$result >= 0')]
#[Ensures('$result * $perPage >= $totalItems')]
#[Ensures('$totalItems === 0 || ($result - 1) * $perPage < $totalItems')]
public static function pageCount(int $totalItems, int $perPage): int
{
    return intdiv($totalItems + $perPage - 1, $perPage);
}
```

PHPStan reports nothing for this method. That silence is a proof: for every `$totalItems` from 0 to 100,000,000 and every `$perPage` from 1 to 1,000, the result is never negative, the pages hold every item, and the last page is never empty. Without being asked, the extension also proved that `$totalItems + $perPage - 1` cannot overflow and that `intdiv()` never divides by zero.

## Real code, not one-liners

This shipping fee, from [`examples/RealWorld/Shipping.php`](examples/RealWorld/Shipping.php), has free shipping, a fee per zone, a weight surcharge, an express supplement and a cap. `implies(a, b)` means "if a, then b":

```php
/**
 * @param int<0, 100000> $weightGrams
 * @param int<0, 100000000> $orderCents
 */
#[Ensures('$result >= 0 && $result <= 5000')]
#[Ensures('implies($zone === ShippingZone::Domestic && !$express && $orderCents >= 5000, $result === 0)')]
#[Ensures('implies($express, $result >= 1480)')]
public static function shippingCents(ShippingZone $zone, int $weightGrams, int $orderCents, bool $express): int
{
    if ($zone === ShippingZone::Domestic && !$express && $orderCents >= 5000) {
        return 0;
    }

    $base = match ($zone) {
        ShippingZone::Domestic => 490,
        ShippingZone::Europe => 1290,
        ShippingZone::International => 2490,
    };

    $extraGrams = max(0, $weightGrams - 1000);
    $fee = $base + intdiv($extraGrams + 499, 500) * 150;

    if ($express) {
        $fee += 990;
    }

    return min($fee, 5000);
}
```

PHPStan reports nothing: the three rules hold for every zone, weight, order total and option. `shippingCentsBroken()`, in the same file, applies the cap before the express supplement. Tests with a light parcel, or a heavy one without express, pass. The extension finds the combination that fails (another run may print another one):

```
Shipping.php:49: Postcondition #[Ensures('$result <= 5000')] can be violated.
Counterexample: $zone = ShippingZone::Domestic, $weightGrams = 16001, $orderCents = 0, $express = true => $result = 5990 (return at line 65).
```

A longer body does not need a longer contract: every branch, and every loop iteration up to a bound, is translated into logic, and all paths are checked at once. A body can contain:

- **Control flow:** `if`/`elseif`/`else`, `match`, ternaries, early `return`, guards that `throw`, and `foreach` over a list: of any length when each element is looked at on its own, and up to a bound such as `#[Requires('count($lines) <= 20')]` when the loop accumulates.
- **Values:** `int` with PHPDoc ranges, `float` as exact IEEE 754, `bool`, `string`, enums, nullable types, unions such as `int|false`, readonly data classes.
- **Arrays:** lists, shapes such as `array{net: int, vat: int}`, `array<string, V>` and `array<int, V>`, with `count()`, `isset()`, `??`, `in_array()` and `array_sum()`. Every key that is read is proven to exist.
- **Calls** to methods of the same file or another one. The called method's body is checked in place, so it needs no contract.
- **System constants** such as `PHP_EOL` and `DIRECTORY_SEPARATOR`, proven for Linux, macOS and Windows.

Not yet: `while`, `for` and `do` loops, recursion, `try`/`catch`, mutable objects, calls through an interface, `array_map()`, `round()` outside PHP 8.3 to 8.5, most string functions, the parts of a date (two dates can be compared). Code outside this subset is reported as `contracts.unsupported`, never skipped. See [Supported types](docs/types.md), [The supported PHP subset](docs/writing-contracts.md#the-supported-php-subset) and [Limits and roadmap](docs/limits-and-roadmap.md).

## Good fit, not a fit

The extension checks **pure methods**: methods that compute a result from their inputs only. Business rules are the main use, but not the only one.

| Good fit | Not a fit |
|---|---|
| **Business rules:** prices, discounts, refunds, VAT rounding, shipping fees. | **Input and output:** database, files, HTTP, clock and randomness are rejected. Pass the values in as parameters. |
| **Validation:** `Uploads::isAllowedImageBroken()` is caught accepting names that do not end in `.png` or `.jpg`. | **Changing state:** objects with writable properties, and calls through an interface, are rejected. |
| **Status changes:** which order status can follow which, proven for every pair. | **Security or speed audits:** only methods with an attribute are checked, against their own contracts. |
| **Guards that throw:** `#[Throws]` proves that `ErpCode::from()` throws exactly when the id is out of range. | **Replacing tests:** callers outside verified code are not checked against `#[Requires]`, and PHPDoc types are trusted. |
| **Crash checks with no rule to write:** `#[Pure]` alone finds overflows, divisions by zero, an incomplete `match` and a missing `return`. | |

## How it works

The extension turns the method body and its contracts into equations and hands them to [Z3](https://github.com/Z3Prover/z3). Z3 is a **solver**: an open-source program from Microsoft Research that searches for values satisfying a set of equations. The question it gets is: "is there an input, within the declared types and ranges, for which the code runs and the contract is false?"

- **No such input exists.** The rule is proven, and PHPStan says nothing.
- **Z3 finds one.** PHPStan reports an error with that input, the counterexample.
- **Z3 cannot decide in time.** PHPStan reports `contracts.unknown`. An undecided check never counts as a pass.

Your code is never run. Z3 runs on your machine, and no service is involved. The translation is described in [How it works](docs/how-it-works.md).

## The attributes

| Attribute | Meaning |
|---|---|
| `#[Requires('expr')]` | A **precondition**: what must be true of the inputs when the method is called. The proof assumes it. |
| `#[Ensures('expr')]` | A **postcondition**: what the method guarantees when it returns. `$result` is the returned value. |
| `#[Throws(E::class, when: 'expr')]` | The method throws `E` exactly when `expr` holds on entry. Any other `throw` must be unreachable. |
| `#[Pure]` | No rule of your own: only the automatic checks run (overflow, division by zero, a `match` without a matching arm, a missing `return`...). |

Only methods that carry one of these attributes are checked, so you can start with a single method. For example, from [`examples/Pricing.php`](examples/Pricing.php):

```php
#[Requires('$nights >= 1 && $nights <= 365')]
#[Ensures('$result >= 0')]
#[Ensures('$result <= $unitPriceCents * $nights')]
public static function stayTotal(int $unitPriceCents, int $nights, int $discountPercent): int
```

The whole contract language is in [Writing contracts](docs/writing-contracts.md#the-contract-language).

## What a green run proves, and what it does not

For every input allowed by the native types, the PHPDoc ranges and the `#[Requires]`, a method that passes:

- satisfies every `#[Ensures]`,
- has no integer overflow, division by zero, unhandled `match`, invalid `Enum::from()` value, missing `return` or read of a missing array key,
- throws only the exceptions that a `#[Throws]` declares, under its condition,
- returns a value that its declared return type allows.

It does not prove:

- **That callers respect the preconditions.** A call from another verified method is checked against the callee's `#[Requires]`. A call from ordinary code is not. PHPDoc ranges are checked by PHPStan itself wherever it sees the caller.
- **That the translation is free of bugs.** It is tested against PHP itself, and every counterexample is replayed in PHP, but the translator is not itself proven.

The full list, with the reasons, is in [Limits and roadmap](docs/limits-and-roadmap.md).

## Try it

You need PHP 8.3 or later and PHPStan 2.3.6 or later. The package is not on Packagist yet, so install it from GitHub:

```bash
composer config repositories.phpstan-contracts vcs https://github.com/shaffe-fr/phpstan-contracts
composer require --dev shaffe-fr/phpstan-contracts:dev-main
vendor/bin/phpstan-contracts-install-z3
```

The last command downloads the official Z3 build for your system into a per-user cache and checks it against SHA-256 hashes written in the package. It needs `ext-zip`, `ext-openssl` and `allow_url_fopen`. You can use a Z3 from your package manager instead (`apt install z3`, `brew install z3`, `winget install Z3Prover.Z3`), see [Install Z3](docs/getting-started.md#install-z3).

With `phpstan/extension-installer`, the extension is registered automatically. Otherwise, add it to `phpstan.neon`:

```neon
includes:
	- vendor/shaffe-fr/phpstan-contracts/extension.neon
```

Then add a contract to one method and run `vendor/bin/phpstan analyse` as usual. [Getting started](docs/getting-started.md) walks through a first proof and the configuration.

## Speed

Only methods with a contract go to Z3, and most of them take a fraction of a second. Multiplying two variables, dividing by a variable inside a loop, or float arithmetic can be slow or undecidable: the answer is then `contracts.unknown`. Each check is limited to 10 seconds (`contracts.timeoutMs`) and each method to 60 seconds (`contracts.methodBudgetMs`). Answers are kept in a cache between runs, so unchanged methods are not asked again. See [Cost](docs/getting-started.md#cost) and [When Z3 gives up](docs/writing-contracts.md#when-z3-gives-up).

## With AI-written code

A contract is a short rule that you review once. Whoever changes the body, a person or a coding agent, the proof is redone on every run, and a counterexample tells exactly which input fails. An agent can write the contract first, run `vendor/bin/phpstan analyse`, and fix its code until PHPStan is silent. No language model takes part in the verification.

## Learn more

| | |
|---|---|
| [Getting started](docs/getting-started.md) | Install, first proof, configuration |
| [Writing contracts](docs/writing-contracts.md) | The attributes, the contract language, every diagnostic |
| [Supported types](docs/types.md) | What each type can do, with the bugs found in each |
| [Real-world examples](docs/real-world-examples.md) | Pagination, VAT, installments, refunds, rate limits, checkout and more, each with the bug the extension found |
| [How it works](docs/how-it-works.md) | From PHP to Z3 and back |
| [Limits and roadmap](docs/limits-and-roadmap.md) | What a green run guarantees, and what comes next |
| [Testing](docs/testing.md) | How the extension itself is tested |

To run the bundled examples from a clone of this repository:

```bash
composer install
php bin/phpstan-contracts-install-z3
vendor/bin/phpstan analyse
```

The run reports errors on purpose: the examples include broken methods to show what a counterexample looks like. [Running the examples](docs/README.md#running-the-examples) lists them.

## Status

Early MVP, tested with Z3 5.4.1, PHP 8.3 to 8.5 and PHPStan 2.3.6 and later. The CI runs on Linux (PHP 8.3, 8.4 and 8.5), Windows and macOS (PHP 8.5). Feedback and real-world contracts are welcome: open an issue.

## License

MIT

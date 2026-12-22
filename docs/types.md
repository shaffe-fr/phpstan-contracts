# Supported types

A verified method can take and return the types below. Anything else is rejected with `contracts.unsupported` and a message that names the type.

| Type | Forms accepted | How Z3 sees it |
|---|---|---|
| [`int`](#int) | `int`, `int<min, max>`, constants | unbounded integers, bounded to 64 bits by the safety checks |
| [`bool`](#bool) | `bool`, `true`, `false` | booleans |
| [`float`](#float) | `float` | IEEE 754 binary64, round to nearest even |
| [`string`](#string) | `string`, `non-empty-string` | strings of bytes |
| [enums](#enums) | pure and backed | one constructor per case |
| [nullable](#nullable-values) | `?T`, `T\|null` for any type in this table | a value that is either none or some |
| [data classes](#readonly-data-classes) | concrete classes with public readonly properties, which may extend a framework base class | a record of the public readonly properties |
| [dates](#dates) | `DateTimeInterface`, `DateTimeImmutable`, `DateTime` and their subclasses, as a parameter or a data class property | whether the value is null, and `<`, `<=`, `>`, `>=`, `==`, `!=` between two dates |
| [object shapes](#object-shapes) | `object{id: int, active: bool}` of PHPDoc, as an input | a record of the properties, read only |
| [lists](#lists) | `list<T>`, `non-empty-list<T>`, with `T` any type of this table except a list | a length and an SMT array of elements |
| [array shapes](#array-shapes) | `array{net: int, vat: int}`, with string keys | a record of the fields |
| [unions](#union-types) | `int\|float`, `float\|string`, `int\|false`, `'kg'\|'g'`, `Kg\|Lb`, and these with `null` | one constructor per member, with the member's value |
| [associative arrays](#associative-arrays) | `array<string, V>`, `array<int, V>`, `non-empty-array<K, V>`, with `V` any type of this table except an array | the keys in insertion order, and a value for each key |

Not supported: arrays with mixed or untyped keys (`array`, `array<int|string, V>`), lists of lists, maps of arrays, unions with an array, `mixed`, `object`, `callable`, closures, `iterable`, `void`, `never`, interfaces and abstract classes (apart from `DateTimeInterface`), and classes without any `public readonly` property that can be modelled. A class can have mutable properties as long as the proof does not read them.

A class constant whose value is a single `int`, `float`, `string`, `bool` or enum case, such as `self::OFFSET` or `ErpCode::RANGE_END`, is inlined as that value, in the body and in contracts. A constant array of such values, such as `self::FACTORS`, is read as the array PHP builds, a lookup table. The value is computed by the extension from the initializer, as PHP computes it, and an initializer it cannot evaluate exactly is rejected. `static::` needs a final class or a final constant. See [Class constants, `self` and `$this`](writing-contracts.md#class-constants-self-and-this).

The rest of this page describes each type: what it can do, what it cannot, and the real bugs that the prover found in the [examples](real-world-examples.md).

## int

`int` is the full 64-bit PHP range unless a PHPDoc range narrows it (`@param int<1, 365> $nights`, `@var int<0, 100> $percent` on a property). A bound, or a whole PHPDoc type, may read a constant or an enum, such as `int<0, Limits::MAX>`, `Limits::MAX`, `key-of<self::T>`, `value-of<Status>`, through a `@phpstan-type` alias or an imported one: PHPStan computes such a type from its own reading of the constant, so it is accepted only when the extension evaluates every constant the type reads and PHPStan's reading of it is exactly that value. Otherwise it is rejected, naming the constant: `key-of<self::T>` with `T = [-5 => 'a', 'b']` (PHPStan numbers the second key 0, PHP -4), a `float` constant written as an int (PHPStan reads the int 5, PHP holds 5.0), or a constant whose initializer the extension cannot evaluate. The range is an assumption for inputs and, on a returned value, something the method must honour (see [`contracts.returnType`](#data-classes-and-the-return-type)).

In the body, every operation that can leave the 64-bit range is checked. In a contract, integers are mathematical. See [Writing contracts](writing-contracts.md#the-contract-language).

## bool

`bool` needs no explanation, with one rule about truthiness. In the body, an `int` can be a condition, `if ($flag)` or `!$code->is_active`: it is true exactly when it is not `0`, which has no edge case. A contract must still compare, as in `$code->is_active !== 0`. Every other type is rejected as a condition: a float (`0.0`, `-0.0`, `NAN`), a string (`"0"`), a nullable value or a union, each with its own rule in PHP. Write the comparison, such as `$x !== null` or `$s !== '`.

## float

A `float` is modelled exactly as an IEEE 754 binary64 number with round-to-nearest-even, which is what PHP computes on every common 64-bit platform. The prover therefore reasons about the rounding, the infinities, `NAN` and the two zeros, not about real numbers.

| Supported | Notes |
|---|---|
| literals, `NAN`, `INF`, `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN` | |
| `+ - *`, unary `-` | |
| `/` | PHP throws on a zero divisor, so each division carries a `contracts.divisionByZero` check. `0.0` and `-0.0` both count. |
| `< <= > >= == === != !==` | IEEE comparisons: `NAN === NAN` is false, `0.0 === -0.0` is true. |
| `abs()`, `floor()`, `ceil()`, `sqrt()` | |
| `(int) ceil($a / $b)`, `(int) floor($a / $b)`, `(int) ($a / $b)` on two ints | See [Rounding a quotient of ints](#rounding-a-quotient-of-ints) below. |
| `round($x)`, `round($x, 2)` | When the code runs on PHP 8.3, 8.4 or 8.5, as PHPStan reads it from `phpVersion` or from the `php` constraint of `composer.json` (such as `"php": "8.4.*"`), with the default rounding mode and a precision that is an integer literal from 0 to 15 (0 to 7 with PHP 8.3). See [round()](#round) below. |
| `is_nan()`, `is_infinite()`, `is_finite()` | The way to exclude `NAN` and infinities in a contract. |
| `(float) $int`, `(int) $float` | `(int)` truncates toward zero and carries a `contracts.invalidCast` check: for `NAN`, infinities and values outside the `int` range, PHP 8.3 and 8.4 wrap the value or return 0, and PHP 8.5 also raises a warning. |

An `int` mixed with a `float` is converted to a `float` first, as PHP does. `$int === $float` is rejected, because it is always false in PHP.

Not supported: `round()` with a rounding mode, a precision that is not a literal, or on PHP versions other than 8.3, 8.4 and 8.5, `min()` and `max()` on floats (the ordering of `NAN` is not modelled), `**`, `%`, `fmod()`, `fdiv()`, trigonometric, exponential and logarithmic functions.

### Rounding a quotient of ints

`$a / $b` on two ints is an int when the division is exact and a float otherwise, so it is refused on its own. Rounded and cast to `int` at once, it is a whole number that the proof handles as integer arithmetic, without any float:

```php
/**
 * @param int<0, 1000000> $items
 * @param int<1, 500> $perPage
 */
#[Ensures('$result * $perPage >= $items')]
#[Ensures('$items === 0 || ($result - 1) * $perPage < $items')]
public static function pageCount(int $items, int $perPage): int
{
    return (int) ceil($items / $perPage);
}
```

`(int) floor($a / $b)` and `(int) ($a / $b)` work the same way. PHP computes the quotient as a float, which rounds to the right side of every integer as long as both operands are between `-2 ** 53` and `2 ** 53`. `contracts.inexactQuotient` reports operands that can be beyond. The cast must be written around the call: `$pages = ceil($a / $b);` keeps a float and is refused.

**A `float` must be native.** PHP converts an `int` to a `float` only for a parameter or a property whose native type is `float` or `?float`. A parameter or a property that is `float` in PHPDoc only, such as `mixed $x` with `@param float $x`, keeps an `int` that a caller passes, and PHPStan accepts that call, so it is rejected rather than modelled as a float (see the messages in [Writing contracts](writing-contracts.md#types)).

**A `float` parameter includes `NAN` and the infinities** unless the contract excludes them. That is usually the first thing the prover finds:

```php
/**
 * abs() of NAN is NAN, and NAN is not >= 0.0.
 */
#[Ensures('$result >= 0.0')]
public static function magnitude(float $x): float
{
    return abs($x);
}
```

```
Floats.php:76: Postcondition #[Ensures('$result >= 0.0')] can be violated.
Counterexample: $x = NAN => $result = NAN (return at line 79).
```

Excluding it is a precondition:

```php
/**
 * With NaN excluded, the same contract holds.
 */
#[Requires('!is_nan($x)')]
#[Ensures('$result >= 0.0')]
public static function magnitudeOfNumber(float $x): float
{
    return abs($x);
}
```

**Contracts on floats are IEEE too.** Unlike `int`, a contract cannot use the mathematical reals: `$result === $a + ($b + $c)` is computed in floating point. That is what makes the next example possible.

### round()

`round()` is the one float function whose result depends on the PHP version. The C code of `_php_math_round()` has three algorithms over the releases that exist today (8.3.0 to 8.3.38, 8.4.0 to 8.4.29, 8.5.0 to 8.5.14), and the extension reproduces each one operation by operation in binary64:

| PHP versions | Algorithm |
|---|---|
| 8.3.0 to 8.3.38 | the value is first rounded to 15 significant digits, then to the precision: `round(0.49999999999999994)` is `1.0` |
| 8.4.0 to 8.4.25, 8.5.0 to 8.5.10 | the error of the scaling is corrected instead: `round(0.49999999999999994)` is `0.0` |
| 8.4.26 and later, 8.5.11 and later | the same, and an integral value is returned as it is with a precision of 0 ([php-src #22461](https://github.com/php/php-src/pull/22461)): `round(4503599627370498.0)` is no longer `4503599627370500.0` |

The versions are the ones PHPStan analyses for: its `phpVersion` parameter, or the `php` constraint of `composer.json`. A proof holds for every algorithm of those versions, and a counterexample that holds for one of them only says so, such as `no parameters, on PHP 8.3 => $result = 1.0`. A later patch release of 8.3, 8.4 or 8.5 is assumed to keep the algorithm of the latest one, as #22461 shows a patch release can change it; a version that is not released, such as 8.6, is not known, so a range without an upper bound, such as `^8.3`, is rejected:

```
round() is only supported when the code runs on PHP 8.3, 8.4 or 8.5, whose round() the extension reproduces release by release: its result changed in PHP 8.4 and again in PHP 8.4.26 and 8.5.11, and a version that is not released yet can change it again. The code here can run on PHP 8.3.0 to 8.6.99. Give the PHP versions an upper bound in composer.json, such as "php": "~8.3.0 || ~8.4.0 || ~8.5.0" or "8.4.*", or set phpVersion in the PHPStan configuration.
```

A percentage with two decimals, and a whole percentage, are proven within their range:

```php
#[Requires('$ratio >= 0.0 && $ratio <= 1.0')]
#[Ensures('$result >= 0.0 && $result <= 100.0')]
public static function removalPercent(float $ratio): float
{
    return round($ratio * 100, 2);
}
```

```php
#[Requires('$percent >= 0.0 && $percent <= 100.0')]
#[Ensures('$result >= 0 && $result <= 100')]
public static function discountPercent(float $percent): int
{
    return (int) round($percent);
}
```

The cost depends on the versions. Measured for `removalPercent()` with the default `timeoutMs` of 10000 ms: 4.7 s for 8.4 and 8.5 (both algorithms of 8.4 in one question), 12 s for 8.3 alone, which needs a `timeoutMs` above 12000, and `unknown` within the default budget for 8.3 to 8.5 together, where Z3 reasons about the three algorithms in one question. `discountPercent()` takes 18 s on 8.4 alone, so it needs a `timeoutMs` of about 20000, and `(int) round($ratio * 100)` more than the default `methodBudgetMs` of 60 s. With a precision of 0 on PHP 8.4 and 8.5, the proof also states that `floor($x) <= round($x) <= ceil($x)`, which Z3 does not derive fast from the operations of `round()`: it is a theorem of these algorithms, below 2^52 for the one before #22461, and the test suite proves it with Z3. It made `discountPercent()` 30% faster, and its `(int)` check is now decided within the default `timeoutMs`. Z3 does not settle the same theorem for the algorithm of 8.3 in two minutes, so it is not stated there.

A ratio of two ints computed in the method, as `round((float) $removalCount / $liveCount * 100, 2)`, is out of reach: with both ints in `0..1000000`, Z3 does not settle in two minutes that `(float) $removalCount / $liveCount` lies between `0.0` and `1.0` when `$removalCount <= $liveCount`, whether the division is written as two conversions and a float division or as the real quotient rounded once, which are the same value. Pass the ratio in, or keep the decision on ints, such as `intdiv($removalCount * 20000 + $liveCount, 2 * $liveCount)` for hundredths of a percent rounded half up, and display `(float) $hundredths / 100` from that int.

The default mode written out, `PHP_ROUND_HALF_UP` or `RoundingMode::HalfAwayFromZero` (only when the code cannot run on PHP 8.3, where `RoundingMode` does not exist), is accepted. The other rounding modes (`PHP_ROUND_HALF_EVEN`, `RoundingMode::HalfEven`, ...), a precision that is not a literal, a negative precision and a precision above 15 are rejected, and so is a precision above 7 when the code can run on PHP 8.3: for a value below 1e-8, PHP 8.3 computes `log10()` and `pow()` of the C library, whose last bit can differ from one system to another, and up to 7 places such a value rounds to a zero whatever they return.

PHPStan itself does not tell the versions of `round()` apart: it only infers that the result lies between `floor()` and `ceil()` of the value, which is true of every version.
### Real floating-point bugs

The `0.1 + 0.2` kind of surprise is only the start. Addition is not associative, so regrouping a sum changes it:

```php
/**
 * Regrouping a sum: float addition is not associative.
 */
#[Requires('is_finite($a) && is_finite($b) && is_finite($c)')]
#[Ensures('$result === $a + ($b + $c)')]
public static function sumRegrouped(float $a, float $b, float $c): float
{
    return ($a + $b) + $c;
}
```

```
Floats.php:67: Postcondition #[Ensures('$result === $a + ($b + $c)')] can be violated.
Counterexample: $a = 2.8823037615174624E+17, $b = -88040.40594005468, $c = 88064.40618419624
=> $result = 2.882303761517463E+17 (return at line 70).
```

Converting a price to cents by multiplying and truncating loses a cent for some prices, and 19.99 is one of them:

```php
/**
 * Converts a price to cents the way it is often written. Not every price survives it.
 */
#[Ensures('$result === 1999')]
public static function listPriceCents(): int
{
    return (int) floor(19.99 * 100.0);
}
```

```
Floats.php:46: Postcondition #[Ensures('$result === 1999')] can be violated.
Counterexample: no parameters => $result = 1998 (return at line 49).
```

The midpoint of two prices overflows to `INF` for huge bounds. The first version is the usual one. The second is the textbook fix for the integer version of this bug, and it does not work for floats, because `$high - $low` itself overflows when the bounds have opposite signs:

```php
#[Requires('is_finite($low) && is_finite($high) && $low <= $high')]
#[Ensures('is_finite($result)')]
public static function midpointBroken(float $low, float $high): float
{
    return ($low + $high) * 0.5;
}
```

```
Floats.php:16: Postcondition #[Ensures('is_finite($result)')] can be violated.
Counterexample: $low = 8.988465674574144E+307, $high = 1.7836486572363865E+308
=> $result = INF (return at line 19).
```

```php
#[Requires('is_finite($low) && is_finite($high) && $low <= $high')]
#[Ensures('is_finite($result)')]
public static function midpointSubtractBroken(float $low, float $high): float
{
    return $low + ($high - $low) * 0.5;
}
```

```
Floats.php:27: Postcondition #[Ensures('is_finite($result)')] can be violated.
Counterexample: $low = -1.7967617795809496E+308, $high = 9.3135528136621E+304
=> $result = INF (return at line 30).
```

Halving each bound first stays in range and is proven:

```php
#[Requires('is_finite($low) && is_finite($high) && $low <= $high')]
#[Ensures('is_finite($result)')]
public static function midpoint(float $low, float $high): float
{
    return $low * 0.5 + $high * 0.5;
}
```

A property that does hold, and is proven: adding 20% VAT to a non-negative net price never lowers it, even though the multiplication rounds.

```php
#[Requires('is_finite($net) && $net >= 0.0')]
#[Ensures('$result >= $net')]
#[Ensures('!is_nan($result)')]
public static function withVat(float $net): float
{
    return $net * 1.2;
}
```

### What is slow

The floating-point theory is exact and expensive. On the reference machine, the float methods of the examples take between 0.2 and 4.7 seconds each, against about 0.2 seconds for an integer, string or enum method. The time comes from the operations that the solver has to reason about bit by bit:

- **Multiplying two float variables** is the worst case: Z3 reasons about a 53-bit by 53-bit multiplier. `SolverLimits::scaled` states that `$price * $ratio <= $price` for a `$ratio` in `[0, 1]`, which is true, and Z3 does not decide it within 30 seconds, nor within a minute.
- **Division** costs more than multiplication. Halving with `* 0.5` gives exactly the same values as `/ 2.0` and is decided much faster:

| Method body | With `/ 2.0` | With `* 0.5` |
|---|---|---|
| `($low + $high)` halved | 2.1 s | 0.6 s |
| `$low + ($high - $low)` halved | 9.6 s | 2.8 s |
| `$low` and `$high` halved separately | not decided in the 10 s default | 1.7 s |

The times are for the whole method, all its checks included.

The usual workarounds are to multiply by a constant instead of dividing or multiplying by a variable, to keep the number of operations in a method small, to raise `timeoutMs`, and to keep money in integer cents.

## string

A PHP string is a sequence of bytes, and the prover models it as exactly that: every character of a string is in `0..255`. `strlen()` counts bytes, so `strlen('€')` is 3, which is what PHP returns.

| Supported | Notes |
|---|---|
| string literals | Including non-ASCII ones, which become their UTF-8 bytes. |
| `===`, `!==` | |
| `$a . $b`, `.=` | Between strings and ints. An int becomes its decimal digits, with a `-` when it is negative, which is what PHP prints. |
| `"Ships in $days days"`, `"Order #{$id}"`, `"($point->x, $point->y)"` | Interpolation of strings and ints, with the same conversion. |
| `(string) $n` | On an int or a string. |
| `strlen()` | |
| `str_starts_with()`, `str_ends_with()`, `str_contains()` | The needle may be empty. |
| `trim($s)`, `trim($s, "/")` | The characters must be a string literal, without a `..` range. Without them, the code must run only on PHP versions below 8.6, or only from 8.6 on, as PHPStan reads it from `phpVersion` or from the `php` constraint of `composer.json`: PHP 8.6 added the form feed `"\f"` to the default ones. With `"php": "^8.3"`, write them: `trim($s, " \n\r\t\v\0")`. |
| `in_array($code, ['EUR', 'USD'], true)` | Only with `strict: true`, which compares with `===`. |
| `non-empty-string` | Adds `strlen($s) > 0` as an assumption. |

Not supported: `==` and `!=` on strings (PHP compares two numeric strings as numbers, so `"1e1" == "10"`), `<` and `>`, converting a `float` or a `bool` to a string (a float is printed according to the `precision` setting), `substr()`, `strpos()`, `ltrim()`, `rtrim()`, case functions, `sprintf()`, `explode()`, and regular expressions.

A label built from a count is the usual place for the conversion. The version that forgets the singular is refuted:

```php
/**
 * @param int<1, 60> $days
 */
#[Ensures('implies($days === 1, $result === "Ships in 1 day")')]
public static function inStockDelayBroken(int $days): string
{
    return "Ships in $days days";
}
```

```
DeliveryLabel.php:30: Postcondition #[Ensures('implies($days === 1, $result === "Ships in 1 day")')] can be violated.
Counterexample: $days = 1 => $result = 'Ships in 1 days' (return at line 33).
```

In a contract, the attribute argument is a single-quoted PHP string, so write string literals with double quotes: `#[Ensures('$result === "EUR"')]`.

A string in a counterexample is printed as the PHP literal you would write: `'.jpg'`, or `"\xC2\xA3"` when it contains bytes that are not printable ASCII.

### Real string bugs

**A file name check that looks at the extension anywhere.** The first version is correct. The second uses `str_contains()`, which also accepts `shell.png.php`-style names:

```php
/**
 * Accepts only PNG and JPEG file names that have a name before the extension.
 */
#[Ensures('implies($result, str_ends_with($filename, ".png") || str_ends_with($filename, ".jpg"))')]
#[Ensures('implies($result, strlen($filename) > 4)')]
#[Ensures('implies(str_ends_with($filename, ".png") && strlen($filename) > 4, $result)')]
public static function isAllowedImage(string $filename): bool
{
    return (str_ends_with($filename, '.png') || str_ends_with($filename, '.jpg')) && strlen($filename) > 4;
}
```

```php
/**
 * Checks that the name contains an image extension, which also accepts "shell.png.php".
 */
#[Ensures('implies($result, str_ends_with($filename, ".png") || str_ends_with($filename, ".jpg"))')]
public static function isAllowedImageBroken(string $filename): bool
{
    return str_contains($filename, '.png') || str_contains($filename, '.jpg');
}
```

```
Uploads.php:35: Postcondition #[Ensures('implies($result, str_ends_with($filename, ".png") || str_ends_with($filename, ".jpg"))')]
can be violated. Counterexample: $filename = '.jpgg' => $result = true (return at line 38).
```

The version that only checks the ending is wrong in a smaller way: the file name `.jpg`, a hidden file with no name, passes.

```php
/**
 * Only looks at the extension, so the name ".jpg" (a hidden file with no name) passes.
 */
#[Ensures('implies($result, strlen($filename) > 4)')]
public static function isAllowedImageNaive(string $filename): bool
{
    return str_ends_with($filename, '.png') || str_ends_with($filename, '.jpg');
}
```

```
Uploads.php:26: Postcondition #[Ensures('implies($result, strlen($filename) > 4)')] can be violated.
Counterexample: $filename = '.jpg' => $result = true (return at line 29).
```

**A storage key that can start with a separator.** `<tenant>/<name>` starts with `/` when the tenant is empty, and the contract can be proven only once the tenant is constrained:

```php
/**
 * Same, without any rule on the tenant.
 */
#[Ensures('!str_starts_with($result, "/")')]
public static function storageKeyBroken(string $tenant, string $name): string
{
    return $tenant . '/' . $name;
}
```

```
Uploads.php:80: Postcondition #[Ensures('!str_starts_with($result, "/")')] can be violated.
Counterexample: $tenant = '', $name = '' => $result = '/' (return at line 83).
```

```php
/**
 * Builds a storage key: "<tenant>/<name>", never starting with a separator.
 *
 * @param non-empty-string $tenant
 */
#[Requires('!str_starts_with($tenant, "/")')]
#[Ensures('strlen($result) === strlen($tenant) + 1 + strlen($name)')]
#[Ensures('str_starts_with($result, $tenant)')]
#[Ensures('!str_starts_with($result, "/")')]
public static function storageKey(string $tenant, string $name): string
{
    return $tenant . '/' . $name;
}
```

Validation rules are the everyday use of strings. Both of these are proven, including the converse direction that a rule accepts everything it should:

```php
/**
 * Staff coupon codes look like "STAFF-" followed by 6 characters.
 */
#[Ensures('implies($result, strlen($code) === 12)')]
#[Ensures('implies($result, str_starts_with($code, "STAFF-"))')]
#[Ensures('implies($code === "STAFF-ABC123", $result)')]
public static function isStaffCode(string $code): bool
{
    return str_starts_with($code, 'STAFF-') && strlen($code) === 12;
}
```

```php
/**
 * 3 to 20 characters, no space.
 */
#[Ensures('implies($result, strlen($username) >= 3 && strlen($username) <= 20)')]
#[Ensures('implies($result, !str_contains($username, " "))')]
#[Ensures('implies(strlen($username) === 3 && !str_contains($username, " "), $result)')]
public static function isValidUsername(string $username): bool
{
    return strlen($username) >= 3 && strlen($username) <= 20 && !str_contains($username, ' ');
}
```

**Bytes are not characters.** A currency symbol is one character and up to three bytes:

```php
/**
 * Assumes one character is one byte, which is not true of "€" and "£".
 */
#[Ensures('strlen($result) === 1')]
public static function symbolBroken(Currency $currency): string
{
    return match ($currency) {
        Currency::Eur => '€',
        Currency::Usd => '$',
        Currency::Gbp => '£',
    };
}
```

```
CurrencyParser.php:58: Postcondition #[Ensures('strlen($result) === 1')] can be violated.
Counterexample: $currency = Currency::Gbp => $result = "\xC2\xA3" (return at line 61).
```

The correct contract is stated in bytes, and it is proven:

```php
/**
 * strlen() counts bytes: "€" takes 3, "£" takes 2 and "$" takes 1.
 */
#[Ensures('strlen($result) >= 1 && strlen($result) <= 3')]
#[Ensures('implies($currency === Currency::Usd, strlen($result) === 1)')]
public static function symbol(Currency $currency): string
{
    return match ($currency) {
        Currency::Eur => '€',
        Currency::Usd => '$',
        Currency::Gbp => '£',
    };
}
```

## enums

Pure enums and backed enums, with `int` or `string` backing values.

| Supported | Notes |
|---|---|
| `Status::Paid` | |
| `===`, `!==`, `match ($status)` | A `match` without a `default` must cover every case, or it is reported as `contracts.unhandledMatch`. |
| `$status->value` | Backed enums only. The value has the type of the backing. Every case and constant of the enum must be evaluated by the extension (see [Class constants](writing-contracts.md#class-constants-self-and-this)): `case Os = PHP_OS;` is not, so `->value`, `from()` and `tryFrom()` of that enum are rejected, and its cases can still be used with `->name` and `match`. |
| `$status->name` | A `string`. |
| `Status::from($value)` | Carries a `contracts.invalidEnumValue` check: it throws `ValueError` for a value that is not a backing value. |
| `Status::tryFrom($value)` | Returns `?Status`. The argument must be of the backing type. |
| `self::Paid`, `static::Paid`, `self::from()`, `self::tryFrom()` | Inside the enum. An enum cannot be extended, so `static::` is the enum itself. |
| `Rank::from($v)` on a pure enum that declares its own static `from()` | An ordinary [call](writing-contracts.md#calls-to-other-methods): only a backed enum has the built-in one. |
| a constant of the enum, `const DEFAULT = self::Pending;` | Inlined as the case or the scalar it holds. |
| `$this` in an instance method | One of the cases: `===`, `!==`, `match ($this)`, `$this->value`, `$this->name`, and in contracts. |
| `in_array($this, [self::Paid, self::Shipped])` | With or without `strict: true`: enum cases compare by identity either way. The list can be a constant, `in_array($this, self::FINAL_STATES)`. |
| `enum Status: string implements Labelled`, where `interface Labelled extends \BackedEnum` | The interface may extend `UnitEnum` or `BackedEnum` directly or through other interfaces. An interface that declares `cases()`, `from()` or `tryFrom()` itself is rejected: PHP then checks the built-in method against that declaration, which the extension does not model. Rename the method in the interface. An enum that PHP refuses to declare is rejected too: one that declares `cases()` itself, or `from()` or `tryFrom()` when it is backed (`Cannot redeclare`), or that leaves a method of one of its interfaces without a body (`must implement 1 abstract method`), such as a `from()` that an interface requires of a pure enum. |

`$this->isFinal()` and `$other->level()` work wherever the method is declared: the call is translated with the body of the method, see [Calls to other methods](writing-contracts.md#calls-to-other-methods). An enum in one file can be used by the rules of another: [`LoyaltyTier.php`](../examples/RealWorld/LoyaltyTier.php) and [`LoyaltyPricing.php`](../examples/RealWorld/LoyaltyPricing.php).

Not supported: `cases()` (it has no body to translate: write the cases you need as a list, such as `[Suit::Hearts, Suit::Spades]`), and a case marked `#[\Deprecated]`, whose access triggers a deprecation from PHP 8.4 on.

Parsing an untrusted value is the usual place for a bug. `from()` throws on anything unknown, and the prover shows the input that does it. `tryFrom()` with a default is proven, and the contract can state each case:

```php
/**
 * Currency::from() throws on anything that is not a backing value.
 */
#[Pure]
public static function fromQueryBroken(string $code): Currency
{
    return Currency::from($code);
}
```

```
CurrencyParser.php:29: `\PhpstanContracts\Examples\RealWorld\Currency::from($code)` can throw ValueError: the value may not be a backing value of the enum. Use tryFrom() for untrusted input. Counterexample: $code = ''.
```

```php
/**
 * Currency from an untrusted query-string value, EUR when it is unknown.
 */
#[Ensures('implies($code === "USD", $result === Currency::Usd)')]
#[Ensures('implies($code === "GBP", $result === Currency::Gbp)')]
#[Ensures('implies($code !== "EUR" && $code !== "USD" && $code !== "GBP", $result === Currency::Eur)')]
public static function fromQuery(string $code): Currency
{
    return Currency::tryFrom($code) ?? Currency::Eur;
}
```

The round trip from a case to its value and back is proven, because `from()` is only ever called with a real backing value:

```php
/**
 * Round trip: the backing value of a currency parses back to the same currency.
 */
#[Ensures('$result === $currency')]
public static function roundTrip(Currency $currency): Currency
{
    return Currency::from($currency->value);
}
```

### Enum methods and `$this`

Most enum logic is a `match ($this)`. An enum case has no mutable state, so the method is a function of `$this`, which the prover treats as an implicit parameter. The `match` is checked for exhaustiveness like any other:

```php
#[Ensures('implies($this === StockStatus::InStock, $result)')]
#[Ensures('implies($this === StockStatus::TemporarilyUnavailable, !$result)')]
public function isPurchasable(): bool
{
    return match ($this) {
        self::InStock => true,
        self::OutOfStock, self::TemporarilyUnavailable => false,
    };
}
```

A version that keeps selling during a temporary shortage is refuted, and the counterexample gives `$this` like a parameter:

```php
#[Ensures('implies($this === StockStatus::TemporarilyUnavailable, !$result)')]
public function isPurchasableBroken(): bool
{
    return match ($this) {
        self::InStock, self::TemporarilyUnavailable => true,
        self::OutOfStock => false,
    };
}
```

```
StockStatus.php:34: Postcondition #[Ensures('implies($this === StockStatus::TemporarilyUnavailable, !$result)')] can be violated.
Counterexample: $this = StockStatus::TemporarilyUnavailable => $result = true (return at line 37).
```

Static methods that return the enum's own cases are written with `self::`, and a contract can use it too:

```php
#[Ensures('implies($result === StockAvailability::Immediate, $stockQuantity > 0)')]
#[Ensures('implies($stockQuantity <= 0, $result === self::EndOfLife)')]
public static function resolve(int $stockQuantity): self
{
    if ($stockQuantity > 0) {
        return self::Immediate;
    }

    return self::EndOfLife;
}
```

`resolveBroken`, the same method with `>=` instead of `>`, is refuted:

```
StockAvailability.php:34: Postcondition #[Ensures('implies($result === StockAvailability::Immediate, $stockQuantity > 0)')] can be violated.
Counterexample: $stockQuantity = 0 => $result = StockAvailability::Immediate (return at line 38).
```

## Nullable values

`?int`, `int|null`, `?string`, `?Status`, `?Cart` and the other forms are supported for every type on this page, as parameters, return types, and fields of data classes.

| Supported | Notes |
|---|---|
| `null` | Where a nullable value is expected: a return, an argument of `new`, an assignment to a nullable variable, a `?:` or `match` branch next to a non-null value. |
| `$x === null`, `$x !== null`, `is_null($x)`, `isset($x)` | |
| `$x ?? $default`, `$x ??= $default` | |
| `$object?->field` | Null when `$object` is null. |

Not supported: `$x == null`, which is true for `0`, `""` and `false` as well, and `empty()`.

### Null checks narrow the type

PHP code checks for null and then uses the value. The prover follows the same checks, so `$x + 1` is accepted where PHPStan would accept it, and rejected where PHPStan would not:

| A check | Narrows the value in |
|---|---|
| `if ($x !== null) { ... }` | the `if` branch; the `else` branch for `=== null` |
| `if ($x === null) { return ...; }` | the rest of the method |
| `$x !== null && ...`, `$x === null \|\| ...` | the right operand |
| `$x !== null ? ... : ...` | the matching branch |
| `match (true) { $x === null => ..., default => ... }` | the following arms |
| `match (true) { $x !== null => ..., ... }` | that arm, when the check is its only condition: an arm with several conditions runs when any one holds |
| `$x = 5;` on a nullable variable | the rest of the path |
| `implies($x !== null, ...)` in a contract | the conclusion |

Narrowing also works for fields: after `$cart->coupon !== null`, the expression `$cart->coupon->minimumCents` is accepted. After `$trace?->threshold !== null` or `isset($trace?->threshold)`, both `$trace` and `$trace->threshold` are known not to be null, through every `?->` of the chain. A reassignment of the variable forgets what was known about it.

Without a check, the operation is rejected, and the message says what to do:

```php
/**
 * A nullable operand needs a null check first.
 *
 * @param int<0, 100>|null $percent
 */
#[Pure]
public static function unchecked(?int $percent): int
{
    return $percent + 1;
}
```

```
Nullables.php:79: Expected a number (int or float) but got ?int, which may be null here: check it first with `!== null`, `isset()` or `??`.
```

A variable can start as `null`. Its type comes from the first other value that it receives, so `$best` is a `?int` here:

```php
$best = null;
foreach ($prices as $price) {
    if ($best === null || $price < $best) {
        $best = $price;
    }
}

return $best;
```

A variable that never receives another value has no type, and is rejected: `Cannot infer a type for $x from null; assign a value of the type it will hold, or give a nullable parameter.` When something else is refused before that value is found, the message goes on with it. `[]` does not give a type either.

### Real nullable bugs

An optional page size that forgets to clamp the value that was given:

```php
/**
 * Treats "no limit" as the largest allowed value.
 *
 * @param int<1, 1000>|null $limit
 */
#[Ensures('$result >= 1 && $result <= 100')]
public static function pageSize(?int $limit): int
{
    if ($limit === null) {
        return 20;
    }

    return min($limit, 100);
}
```

The version above is proven. This one is not:

```php
/**
 * Same, but the clamp was forgotten on the explicit value.
 *
 * @param int<1, 1000>|null $limit
 */
#[Ensures('$result >= 1 && $result <= 100')]
public static function pageSizeBroken(?int $limit): int
{
    return $limit ?? 20;
}
```

```
Nullables.php:65: Postcondition #[Ensures('$result >= 1 && $result <= 100')] can be violated.
Counterexample: $limit = 101 => $result = 101 (return at line 68).
```

Two optional discounts, where the contract compares against the values that were given with `??`:

```php
/**
 * The best of two optional discounts, none when neither is set.
 *
 * @param int<0, 100>|null $customerPercent
 * @param int<0, 100>|null $campaignPercent
 */
#[Ensures('$result >= 0 && $result <= 100')]
#[Ensures('$result >= ($customerPercent ?? 0)')]
#[Ensures('$result >= ($campaignPercent ?? 0)')]
#[Ensures('implies($customerPercent === null && $campaignPercent === null, $result === 0)')]
public static function bestDiscount(?int $customerPercent, ?int $campaignPercent): int
{
    return max($customerPercent ?? 0, $campaignPercent ?? 0);
}
```

A nullable result, where the contract states exactly when it is null:

```php
/**
 * Days left before an optional deadline: null when there is none.
 *
 * @param int<0, 100000>|null $deadlineDay
 * @param int<0, 100000> $today
 */
#[Ensures('implies($deadlineDay === null, $result === null)')]
#[Ensures('implies($deadlineDay !== null, $result !== null && $result >= 0)')]
#[Ensures('implies($deadlineDay !== null && $deadlineDay >= $today, $result === $deadlineDay - $today)')]
public static function daysLeft(?int $deadlineDay, int $today): ?int
{
    if ($deadlineDay === null) {
        return null;
    }

    return max(0, $deadlineDay - $today);
}
```

## Readonly data classes

A class can be a parameter, a return type, or a field of another class when all of these hold:

- it is concrete (not an interface, an abstract class or an enum),
- it has at least one `public readonly` property of a supported type, which can itself be nullable or another data class (a `readonly class` qualifies), promoted by the constructor of the class, which is `final` or belongs to a `final` class, and
- it does not refer to itself.

The constructor rule is about initialization: reading a typed property that no one has set throws an `Error`. A property promoted by the constructor is set before the constructor body runs, and when the class or its constructor is final, no subclass constructor can skip that constructor. A property assigned in the constructor body, or promoted by the constructor of a parent class that the class's own constructor may not call, is left out of the model, with the reason. An object created without its constructor, through `ReflectionClass::newInstanceWithoutConstructor()`, `unserialize()` or a lazy object, is outside the guarantee.

The `public readonly` properties of a supported type are the model of an instance. A readonly property cannot change once it is set, whatever the rest of the object does, so the class may hold other properties too: the proof leaves them out, and **reading one of them is rejected** with the reason. This is what lets a DTO that extends a framework base class be verified, whatever the framework (`Spatie\LaravelData\Data` is one example): its own properties are promoted `public readonly`, and the mutable state of the base class is never read. Reading it is the rejection of `PriceContext::hasNoExtraStateBroken()` in [`examples/RealWorld/PriceContext.php`](../examples/RealWorld/PriceContext.php), whose base class [`DataObject`](../examples/RealWorld/DataObject.php) holds a `protected array $state`:

```
PriceContext.php:53: Property PhpstanContracts\Examples\RealWorld\PriceContext::$state must be public and readonly: only immutable data classes are supported.
```

A class whose properties are all left out is rejected as a type. The message names the type first and what is supported. Then it lists the `public readonly` properties whose type is not supported, each with its type and the reason, and only after them the properties that are not public and readonly, which are often inherited. A data framework DTO that holds nothing but Eloquent models and a collection, `LoadedPricing` of [`tests/Fixtures/DataDiagnostics.php`](../tests/Fixtures/DataDiagnostics.php), says what to change instead of pointing at the state of the base class:
```
Type PhpstanContracts\Tests\Fixtures\LoadedPricing is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. None of the public readonly properties of PhpstanContracts\Tests\Fixtures\LoadedPricing can be modelled: $customer (PhpstanContracts\Tests\Fixtures\ModelLike|null): Type PhpstanContracts\Tests\Fixtures\ModelLike is not supported: Property PhpstanContracts\Tests\Fixtures\ModelLike::$attributes must be public and readonly: only immutable data classes are supported; $product (PhpstanContracts\Tests\Fixtures\ModelLike): Type PhpstanContracts\Tests\Fixtures\ModelLike is not supported: Property PhpstanContracts\Tests\Fixtures\ModelLike::$attributes must be public and readonly: only immutable data classes are supported; $lines (PhpstanContracts\Tests\Fixtures\CollectionLike): Type PhpstanContracts\Tests\Fixtures\CollectionLike is not supported: Property PhpstanContracts\Tests\Fixtures\CollectionLike::$items must be public and readonly: only immutable data classes are supported. Its properties that are not public and readonly are not modelled either: $_additional, $_dataContext
```
Five properties are listed at most, then the rest is counted. A class with one property that can be modelled is accepted, and the others are rejected when read, naming the type that is not supported and not a property of it (`PricingWithModel` of the same file has an int and a model):
```
Property PhpstanContracts\Tests\Fixtures\PricingWithModel::$customer cannot be read in a verified method: Type PhpstanContracts\Tests\Fixtures\ModelLike is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. Property PhpstanContracts\Tests\Fixtures\ModelLike::$attributes must be public and readonly: only immutable data classes are supported.
```

The classes of the examples:

```php
final readonly class Coupon
{
    public function __construct(
        public string $code,
        /** @var int<1, 100> */
        public int $percent,
        /** @var int<0, 100000000>|null */
        public ?int $minimumCents,
    ) {
    }
}
```

```php
final readonly class Cart
{
    public function __construct(
        /** @var int<0, 100000000> */
        public int $subtotalCents,
        public ?Coupon $coupon,
        public Currency $currency,
    ) {
    }
}
```

```php
final readonly class Receipt
{
    public function __construct(
        /** @var int<0, 100000000> */
        public int $discountCents,
        /** @var int<0, 100000000> */
        public int $totalCents,
        public bool $couponApplied,
    ) {
    }
}
```

| Supported | Notes |
|---|---|
| `$cart->subtotalCents`, `$cart->coupon->percent` | Nested reads. A nullable object needs a null check or `?->`. |
| `$cart->coupon?->minimumCents` | |
| `new Receipt(0, $total, false)` | Positional or named arguments, all of them. Only for classes whose constructor, declared in any file, does nothing but promote every modelled property, can be called from the verified method and is not `#[\Deprecated]`, and that have no destructor. The properties left out of the model keep their default value, or stay uninitialized, and cannot be read. |
| `$this->onHand` in a method of the class, `new self(...)` | `$this` is an implicit parameter of the class, with the same domain as any other. |

A method of the class, declared in any file, such as `$this->available()` or a getter, can be called if the class is `final`, or the method `final` or `private`: see [Calls to other methods](writing-contracts.md#calls-to-other-methods).

Not supported: reading a property that is left out of the model, reading `$c->x` from a class that declares a private `$x` when `$c` is an instance of a subclass (PHP reads the private property of the calling class), `$a === $b` and `$a == $b` between objects (identity is not modelled, compare the fields), writing to a property, and `instanceof` on anything but a union of data classes, a nullable union or a nullable data class (`$mass instanceof Kg` narrows `Kg|Lb`; it is rejected when a subclass of a member could also be the class, or when the class is not a member).

A data class can carry its own rules. `$this` is a record of its properties, read like a parameter:

```php
#[Ensures('$result >= 0 && $result <= $this->onHand')]
#[Ensures('implies($this->reserved <= $this->onHand, $result === $this->onHand - $this->reserved)')]
public function available(): int
{
    return max(0, $this->onHand - $this->reserved);
}
```

`availableBroken` returns `$this->onHand - $this->reserved` without the `max()`, and is refuted:

```
StockLine.php:35: Postcondition #[Ensures('$result >= 0')] can be violated.
Counterexample: $this = StockLine(onHand: 0, reserved: 1000000) => $result = -1000000 (return at line 38).
```

A constructor that validates its arguments cannot be modelled, so the class can be received as a parameter but not built with `new`. The prover would otherwise skip a possible exception.

```
Rejected.php:155: Cannot instantiate Percentage: its constructor contains logic, which is not verified.
Rejected.php:162: Type PhpstanContracts\Examples\Counter is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. Property PhpstanContracts\Examples\Counter::$count must be public and readonly: only immutable data classes are supported.
```

`new` works for a class declared in another file. [`RefundPolicy.php`](../examples/RealWorld/RefundPolicy.php) builds a `Refund` declared in [`Refund.php`](../examples/RealWorld/Refund.php): the proof reads the constructor where it is declared, and is redone when that file changes. If the constructor gains logic, the callers are rejected instead of staying green, with the reason:

```
Cannot instantiate Busy: its constructor contains logic, which is not verified.
```

### Data classes and the return type

PHPDoc ranges on properties describe the values an instance can hold. For a parameter, they are assumptions of the proof. For a returned object, they are **proof obligations**: the method must not build an object that its own return type excludes. The same holds for any PHPDoc range on a return type, such as `@return int<0, 100>`. The obligation is reported as `contracts.returnType`.

A checkout that applies an optional coupon to a cart, with the contracts that state its rules:

```php
/**
 * Applies an optional coupon to a cart. A coupon with a minimum spend only applies above it.
 *
 * PHPStan cannot see that the total stays non-negative, so it asks about the Receipt
 * constructor argument; the first postcondition below is the proof that answers it.
 */
#[Ensures('$result->totalCents >= 0')]
#[Ensures('$result->discountCents + $result->totalCents === $cart->subtotalCents')]
#[Ensures('implies($cart->coupon === null, !$result->couponApplied && $result->discountCents === 0)')]
#[Ensures('implies($result->couponApplied, $cart->coupon !== null)')]
#[Ensures('implies($result->couponApplied, $result->discountCents <= $cart->subtotalCents)')]
public static function receipt(Cart $cart): Receipt
{
    $coupon = $cart->coupon;
    if ($coupon === null) {
        return new Receipt(0, $cart->subtotalCents, false);
    }

    if ($coupon->minimumCents !== null && $cart->subtotalCents < $coupon->minimumCents) {
        return new Receipt(0, $cart->subtotalCents, false);
    }

    $discount = intdiv($cart->subtotalCents * $coupon->percent, 100);

    return new Receipt($discount, $cart->subtotalCents - $discount, true); // @phpstan-ignore argument.type
}
```

The first postcondition is the one PHPStan cannot establish on its own, hence the `@phpstan-ignore`. The proof covers it.

A version with a flat 5.00 welcome bonus added on top breaks it, for a small cart:

```php
/**
 * A flat 5.00 welcome bonus was added on top of the percentage.
 */
#[Ensures('$result->totalCents >= 0')]
public static function receiptBroken(Cart $cart): Receipt
{
    $coupon = $cart->coupon;
    if ($coupon === null) {
        return new Receipt(0, $cart->subtotalCents, false);
    }

    $discount = intdiv($cart->subtotalCents * $coupon->percent, 100) + 500;

    return new Receipt($discount, $cart->subtotalCents - $discount, true);
}
```

```
Checkout.php:41: Postcondition #[Ensures('$result->totalCents >= 0')] can be violated.
Counterexample: $cart = Cart(subtotalCents: 0, coupon: Coupon(code: '', percent: 100, minimumCents: 0), currency: Currency::Usd)
=> $result = Receipt(discountCents: 500, totalCents: -500, couponApplied: true) (return at line 51).
Checkout.php:42: The returned value can violate the declared return type `PhpstanContracts\Examples\RealWorld\Receipt`.
Counterexample: $cart = Cart(subtotalCents: 0, coupon: Coupon(code: '', percent: 100, minimumCents: 0), currency: Currency::Usd)
=> $result = Receipt(discountCents: 500, totalCents: -500, couponApplied: true) (return at line 51).
```

Objects in a counterexample are printed with their properties, nested ones included, so the failing input can be rebuilt in a test.

The explicit postcondition is reported first, because it says what the rule is. The return-type check is reported after it and is never assumed by the postconditions, so one mistake does not hide the other.

Two more rules over the same classes, with a nullable field read through `?->` and through a nested null check:

```php
/**
 * How much more the customer must spend for the coupon to apply.
 */
#[Ensures('$result >= 0')]
#[Ensures('implies($cart->coupon?->minimumCents === null, $result === 0)')]
public static function minimumShortfall(Cart $cart): int
{
    $minimum = $cart->coupon?->minimumCents;

    return $minimum === null ? 0 : max(0, $minimum - $cart->subtotalCents);
}
```

```php
/**
 * The same rule written with a nested null check instead of a local variable.
 */
#[Ensures('$result === ($cart->coupon !== null && $cart->coupon->minimumCents === null)')]
public static function alwaysApplicable(Cart $cart): bool
{
    return $cart->coupon !== null && $cart->coupon->minimumCents === null;
}
```
## Dates
A `DateTimeInterface`, a `DateTimeImmutable`, a `DateTime`, or a subclass of them such as the date class of a library, can be a parameter of a verified method or a property of a data class, nullable or not. The proof knows two things about such a value: whether it is null, and its order among the other dates. A rule that only asks whether something happened is then verified, and so is the rest of the data class that holds the date:
```php
#[Ensures('$result === ($context->firstValidatedOrderAt === null)')]
public static function isFirstOrder(CustomerContext $context): bool
{
    return $context->firstValidatedOrderAt === null;
}
```
This is exact: `=== null`, `!== null`, `is_null()` and `isset()` give the same answer for every date, so the proof does not need to know which date it is. A counterexample prints any date that is not null, which reproduces it whatever the date:
```
DateRules.php:28: Postcondition #[Ensures('$result === ($context->firstValidatedOrderAt !== null)')] can be violated.
Counterexample: $context = CustomerContext(firstValidatedOrderAt: a DateTimeImmutable, orderCount: 0) => $result = false (return at line 31).
```
| Supported | Notes |
|---|---|
| `$a < $b`, `<=`, `>`, `>=`, `==`, `!=` between two dates that are not null | The order of their instants, see below. |
| `$at === null`, `$at !== null`, `is_null($at)`, `isset($context->at)`, `??` | Null checks narrow the type, as for any nullable value. |
| `$at instanceof \DateTimeInterface`, or a class that the declared type already is | The same as `$at !== null`. |
| `$copy = $at;` | A local variable holds the same date. |
| Rejected | Message |
|---|---|
| a method call, `$at->format('Y')`, or a property read, `$at->precision` | `DateTimeImmutable is a date, and the proof only knows whether it is null and whether it is before or after another date: its value, its methods and its properties are not modelled. Compare it with null, or with another date using <, <=, >, >=, == or !=, or pass what the rule needs, such as a bool or an int, instead.` |
| `$a === $b`, `match ($at)` | The same reason: `===` compares two objects by identity. |
| `$a < $b` where one of them may be null | `A date that may be null cannot be compared with another one: PHP converts null and the date to bools. Check it first with !== null.` |
| `$at < 5` | `A date is only compared with another date, not DateTimeImmutable with int:` and the same reason. |
| `$at instanceof \DateTimeImmutable` on a `DateTimeInterface` | `$at instanceof DateTimeImmutable depends on the class of the date, which is not modelled:` and the same reason. |
| a date as a return type, in a list, a map, a shape or a union, `new \DateTimeImmutable()`, `$this` in a method of a date class, or a parameter of a called method | `Type DateTimeImmutable is not supported here: a date is only modelled as a parameter of the verified method or a property of a data class, of type DateTimeImmutable or ?DateTimeImmutable, and only whether it is null and how it compares with another date can be read. Pass what the rule needs, such as a bool or an int, instead.` In a union, the message is the one of [union types](#union-types). |

### Comparing two dates

PHP orders two dates by the instant they stand for, to the microsecond, whatever their classes and time zones: a `DateTime` in Paris can equal a `CarbonImmutable` in UTC. No subclass can change that. The proof models exactly this order:

```php
#[Requires('$from === null || $to === null || $from <= $to')]
#[Ensures('implies($from !== null && $at < $from, !$result)')]
#[Ensures('implies($from === null && $to === null, $result)')]
public static function isWithin(?LaterDate $from, ?\DateTime $to, \DateTimeInterface $at): bool
{
    if ($from !== null && $from > $at) {
        return false;
    }

    return $to === null || $at < $to;
}
```

A counterexample prints dates in the order that breaks the rule, such as `$until = DateTimeImmutable(1970-01-01 00:00:00 UTC)`. Which day it is does not matter, only which date comes first.

Nothing else is known of a date, so a duration, `modify()`, `isBefore()` or "the same day" is not supported: pass a number of days or a timestamp as an `int`. The proof assumes that a date was built by the constructor of `DateTime` or `DateTimeImmutable`: PHP throws when it compares an object of a subclass whose constructor does not call it.
## Object shapes
`object{allow_custom_price: int<0, 1>, used: int}` in PHPDoc, the type of a row that a query builder or `json_decode()` returns, is accepted as an input: a parameter, an element of a list, or a property of a data class, and as a parameter of a called method (see below). Its properties are read with `->` and `?->`, and modelled like the fields of a data class:
```php
/**
 * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>} $code
 */
#[Ensures('implies($code->allow_custom_price === 1 && $code->allow_quantity_price === 1, $result === null)')]
#[Ensures('implies(!$hasCustomPrice && !$hasQuantityPrice, $result === null)')]
public static function cumulationFailure(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?CumulationFailure
```
A counterexample prints the object as PHP builds it: `$code = (object) ['allow_custom_price' => 1, 'allow_quantity_price' => 0]`.

A called method whose body the proof translates can take the object as a parameter of type `object` with an object shape in PHPDoc, the same shape or one with fewer properties of the same types. PHP passes the same object, so the called method reads the values the caller would; its PHPDoc ranges, such as `int<0, 1>`, are not assumed, as for any parameter of a called method. A method can then be cut in two, the rule for one row proven on its own and the caller proven with it:
```php
/**
 * @param object{allow_custom_price: int<0, 1>, allow_quantity_price: int<0, 1>, label: string, id: int} $code
 */
#[Ensures('implies($code->allow_custom_price === 1 && $code->allow_quantity_price === 1, $result === null)')]
public static function widerShape(object $code, bool $hasCustomPrice, bool $hasQuantityPrice): ?RowFailure
{
    return ObjectShapeCallee::failureOfTwoProperties($code, $hasCustomPrice, $hasQuantityPrice);
}
```

PHP checks none of this type, and an object of any class can have these properties, so the proof rests on an assumption, as for the PHPDoc type of an array: the object holds the declared properties, with values of their types, and reading one runs no code, as for a `stdClass` (no `__get()`, no property hook). A row of a database driver that returns ints as strings breaks it: declare what the driver returns. The method only reads the object, and nothing else runs during the call, so it cannot change.
| Rejected | Message |
|---|---|
| an object shape as a return type | `Type object{amount: int} is only supported where it enters the verified method: as one of its parameters or a parameter of a method it calls, an element of a list or a property of a data class it receives, as the row a query returns. Return a readonly data class or an array shape, or pass the properties the called method needs.` |
| an optional property, `object{label?: string}` | `Type object{amount: int, label?: string} is not supported: the optional property label may be missing, which is not modelled. Make the property required, with a nullable type if it can be null.` |
| a `float` property | `Type object{rate: float} is not supported for an input: an object shape has no native types, so PHP does not convert an int to a float, and the property rate may hold an int. Use int (for example cents) or a data class with a native float property.` |
| an argument without a property that the parameter declares, or with another type for it | `Argument $code of ObjectShapeCallee::failureOfTwoProperties() is an object shape without the property $allow_quantity_price, which the parameter declares.` or `... has the property $allow_quantity_price of type ?int, but the parameter declares it int; declare it with the same type.` |
| a property the shape does not declare | `The object shape of $row has no property $other: declare it in the object{...} type, or PHP raises the warning "Undefined property" and yields null.` |
| a property that the calling class, or the class of a called method that reads the object, declares as private or protected | `$row->hidden is not supported here: ... has a property $hidden that is not public, and PHP reads it instead when the object is an instance of .... Rename the property, or read the object from a class without it.` |
| `$a === $b`, `instanceof`, a method call, an object shape in a union | Each with its reason: objects compare by identity, and the class of the object is not known. |
## Services without state
A `final` class with no instance property, of any visibility, inherited and from a trait included, holds no data, so `$this` has nothing to model. It is accepted as the receiver of a call to another method, in its file or in a parent class of another file, which is how such services are written: a public method that delegates to private helpers. Static properties and class constants are not state.
| Supported | Notes |
|---|---|
| `$this->helper($x)`, `$this->helper($x)->other()` | The call is translated with the body of the helper, and the helper sees the same `$this`. Only in a class without any instance property. |
| the same in a class that is not final | Only for a `final` or `private` method, as for any call. |
| `$this` compared, read for a property or used as a value | `contracts.unsupported`: `Class App\Guard has no instance property, so $this has no state to model: use it only as the receiver of a call, such as $this->helper(). Comparing it, passing it as an argument and reading a property of it are not supported.` |
| `$this` passed as an argument | `contracts.unsupported`: `Type App\Guard is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. App\Guard has no properties to model.`, because the parameter would have the type of a class without state. |
| a class with an instance property, such as a promoted `private readonly` dependency | `contracts.unsupported`: `Object state ($this) is only part of the verified subset in enums, readonly data classes and classes without instance properties. Class App\Guard has the instance property $rate, so $this has state.`, followed by the reason it is not data. |
See [`ReconciliationDeltaGuard`](../examples/RealWorld/ReconciliationDeltaGuard.php) and [Calls to other methods](writing-contracts.md#calls-to-other-methods).
## Lists

A `list<T>` is a PHP array whose keys are `0..n-1` in order. Declare it with `list<T>` or `non-empty-list<T>` in the PHPDoc of a parameter, a return type or a property, next to the native `array`. The element type `T` is any single supported type: `int` (with its range), `bool`, `string`, an enum, a readonly data class, an array shape, `float` (not as an input, see below), or a nullable version of these. The prover sees a length and one element per index.

A list shape whose keys are `0` to `n - 1`, such as `array{?string, ?string}`, is supported as a value a method returns: a list of exactly `n` elements, all of one type, and the length is an obligation. It is rejected as an input, because PHPStan accepts for it an array with more keys, or with its keys in another order, such as after `asort()`: declare `list<T>` with `#[Requires('count($x) === 2')]` instead, which PHPStan does check. Its elements must have the same type, as in a list; `array{int, string}` and an optional element (`array{0: int, 1?: int}`) are rejected. A range on the elements, such as `list<int<0, 10000000>>`, and `non-empty-list` are assumptions on an input, and something the method must honour on a returned list (`contracts.returnType`). A list is assumed to have at most 2^30 elements, which is the most a PHP array can hold.

| Supported | Notes |
|---|---|
| `count($list)` | The length. |
| `$list[$i]` with an `int` index | The element, with the proof obligation that the key exists: PHP raises a warning and yields `null` for a missing key, so a read that can miss is reported as [`contracts.undefinedKey`](writing-contracts.md#what-is-checked-automatically). The guard `$i >= 0 && $i < count($list)`, an early `return`, or a `#[Requires]` discharges it. |
| `isset($list[$i])`, `$list[$i] ?? $default` | No warning and no obligation. On a `list<?T>`, a key that holds `null` behaves like a missing key, as in PHP. |
| `[]`, `[$a, $b]`, `[...$list, $x]`, `[...$first, ...$second]` | A literal whose elements have the same type; `[1, null]` is a `list<?int>`. A spread must be a list. |
| `$list[] = $x;` on a list built in the method | Copy-on-write, like PHP: another variable that held the same list keeps its elements. |
| `in_array($x, $list, true)` | One `===` per element: `NAN` is never found and `-0.0` matches `0.0`, as in PHP. Without `strict: true`, the needle must be an `int`, a `float`, a `bool` or an enum case. |
| `foreach ($list as $item)`, `foreach ($list as $i => $item)` | By value, with `break`, `continue`, `return` and `$out[] = $x` in the body. The proof unrolls the loop up to a bound that a `#[Requires('count($list) <= 20')]` gives, or proves it for any length when no iteration depends on the ones before; `contracts.loopBound` says when neither covers the list. See [Loops](writing-contracts.md#loops). |
| `array_sum($list)` on a `list<int>` | In the body, PHP's sum, with a `contracts.overflow` check on every partial sum because PHP turns the sum into a float when one leaves the `int` range. In a contract, the mathematical sum. |
| `$a === $b`, `!==`, `match ($list)` on lists of `int`, `bool`, `string`, enum cases and their nullable versions | The same count, and identical elements in the same order. |
| passing a list to a called method, returning it, a list in a property or in an array shape | The element type must be the same on both sides. |

Not supported, each with a message that says what to write instead:

| Rejected | Why |
|---|---|
| `while`, `for`, `do`, `foreach` by reference, `foreach` over a shape, a nullable list or anything that is not a list | A `foreach` over a list ends, since the list is finite. Any other loop needs a termination argument, which is not supported yet, and the other forms change the list in place or iterate values that are not modelled. Each message says what to write instead. |
| `$list[$i] = $x`, `unset($list[$i])`, `[$a, $b] = $list` | A write at an index can create a key out of order, `unset()` leaves a gap, and destructuring is not modelled. Only `$list[] = $x` is. |
| `$items[] = $x` on a parameter | PHP appends at the next free key, which can be past `count($items)` after an `unset()` by the caller. Write `$items = [...$items, $x]`, which always builds a list. |
| `list<list<int>>`, `list<array<string, int>>` | A list of lists or an array of arrays is not modelled: `Type list<list<int>> is not supported yet: a list of lists is not modelled. Use a list of data classes or of array shapes.` and `Type list<array<string, int>> is not supported yet: an array of arrays is not modelled. Use an array of data classes or of array shapes.` (or `An array holding arrays is not supported yet: ...` in an expression). |
| `list<float>`, `list<float\|string>` as an input | PHPStan accepts an `int` where the list declares a `float`, and PHP does not convert it. A list of floats can be built in the method and returned. |
| `$a == $b`, `$a < $b` on arrays | Loose equality juggles every element (`[1] == [true]`), and ordering compares by count, then key by key. |
| `$a === $b` on lists of floats, of data classes or of shapes | PHP compares identical arrays by reference first, so `[NAN] === [NAN]` is false, and it compares objects by identity. |
| `array_map()`, `array_sum()` of anything but a `list<int>`, `sort()` and the other array functions | Only `count()`, `in_array()` and `array_sum()` over a `list<int>` are supported. `array_sum()` of floats returns the int `0` for an empty list and a float otherwise, and PHP converts `null`, booleans and numeric strings to numbers. |

### Real list bugs

An order is a list of line amounts. Reading one of them by index is safe only when the index is a key of the list:

```php
/**
 * Amount of the line at $index, or 0 when there is no such line.
 *
 * @param list<int<0, 10000000>> $amounts
 */
#[Ensures('$result >= 0')]
public static function lineAmount(array $amounts, int $index): int
{
    if ($index >= 0 && $index < count($amounts)) {
        return $amounts[$index];
    }

    return 0;
}
```

The version above is proven. This one has the usual off-by-one in the guard:

```php
/**
 * The off-by-one of the guard: when $index equals count($amounts), the key
 * does not exist, PHP emits a warning and reads null.
 *
 * @param list<int<0, 10000000>> $amounts
 */
#[Ensures('$result >= 0')]
public static function lineAmountBroken(array $amounts, int $index): int
{
    if ($index >= 0 && $index <= count($amounts)) {
        return $amounts[$index];
    }

    return 0;
}
```

```
OrderLines.php:39: `$amounts[$index]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null.
Guard the read with `$index >= 0 && $index < count($amounts)` or `isset($amounts[$index])`, or state the range with #[Requires].
Counterexample: $amounts = [], $index = 0.
```

A `non-empty-list` has a first element, so `$amounts[0]` needs no guard. Without the declaration, or in a contract that reads `$result[0]` from a method that can return `[]`, the read is reported.

Building a list is checked against its declared type. A method that appends an amount without validating it can return a list that its PHPDoc excludes:

```php
/**
 * Appends without checking the amount: a negative or too large one ends up in
 * the list, which the declared element range does not allow.
 *
 * @param list<int<0, 10000000>> $amounts
 * @return list<int<0, 10000000>>
 */
#[Ensures('count($result) === count($amounts) + 1')]
public static function withLineBroken(array $amounts, int $amount): array
{
    return [...$amounts, $amount];
}
```

```
OrderLines.php:81: The returned value can violate the declared return type `list<int<0, 10000000>>`.
Counterexample: $amounts = [], $amount = 10000001 => $result = [10000001] (return at line 83).
```

The version that appends only a valid amount, and states that the list grows by at most one element, is proven:

```php
/**
 * Adds a line when its amount is valid, and keeps the order unchanged otherwise.
 *
 * @param list<int<0, 10000000>> $amounts
 * @return list<int<0, 10000000>>
 */
#[Ensures('count($result) <= count($amounts) + 1')]
#[Ensures('count($result) >= count($amounts)')]
public static function withLine(array $amounts, int $amount): array
{
    if ($amount >= 0 && $amount <= 10000000) {
        return [...$amounts, $amount];
    }

    return $amounts;
}
```

Searching a list with `in_array($sku, $blockedSkus, true)` is proven against `implies(count($blockedSkus) === 0, !$result)` in [`OrderLines.php`](../examples/RealWorld/OrderLines.php).
Visiting every element is a loop: the total of an order, a discount split over its lines, the first line above a limit. [Loops](writing-contracts.md#loops) shows how they are proven, with [`OrderTotals.php`](../examples/RealWorld/OrderTotals.php) and [`DiscountSplit.php`](../examples/RealWorld/DiscountSplit.php), including the refuted version of each.

A counterexample prints a list as the PHP literal one would write, `[10000001]`. A list longer than ten elements is printed as `a list of 28224 elements starting with [3, ...]`, with its first element only, but the prover first looks for a shorter one, so this form is rare.

## Array shapes

An array shape, `array{net: int, vat: int}`, is a PHP array with these string keys and values of these types. It is the lightweight cousin of a [data class](#readonly-data-classes): a function can return two related numbers without declaring a class. The prover sees a record with one field per key.

| Supported | Notes |
|---|---|
| a parameter, a return type or a property of type `array{...}` | A range on a field, such as `array{net: int<0, 100>}`, is an assumption on an input and something the method must honour on a returned shape. |
| `$shape['net']` with a string literal key of the shape | The value, with no warning, since the type requires the key. Inside an attribute, write the key with double quotes: `$result["net"]`. |
| `$shape['net'] ?? $default`, `isset($shape['note'])` | For a nullable field. |
| a literal `['net' => $net, 'vat' => $vat]` | The order of the keys is not observable through any supported construct, so a literal may list them in another order than the type. A literal can be returned, passed to a called method, or put in a property. |
| a shape inside a list, a list inside a shape, a shape in a data class | Reading through a list element, such as `$lines[$i]['net'] ?? 0`, is rejected: PHP treats a missing element in the middle of the chain as unset. |

| Rejected | Why |
|---|---|
| `$shape['gross']` for a key the type does not have, `$shape[$key]` | The key must be a string literal naming one of the keys. |
| `$shape['net'] = $x`, `$shape[] = $x`, `unset($shape['net'])` | A shape is not modified: build a new literal. |
| `$a === $b` on two shapes | PHP also compares the order of the keys and any extra keys, which the type does not fix. Compare the fields. |
| `count($shape)`, `in_array($x, $shape)` | The type does not rule out extra keys. |
| `array{net: int, vat?: int}`, `array{int, string}`, `array{}` | Optional keys, int keys and the empty shape are not modelled. |
| `array{rate: float}` as an input | PHPStan accepts an `int` where a field declares a `float`, and PHP does not convert it. Use cents, or a data class with a native `float` property. A shape of floats can be built and returned. |
| keys such as `'1'` in a literal | PHP converts them to int keys. |

### Real array shape bugs

Splitting a gross amount into a net part and its VAT is a classic way to lose a cent. When the VAT is what is left once the net part is known, the two always add up:

```php
/**
 * Splits a gross amount into its net part and its VAT. The VAT is what is left
 * once the net part is known, so the two parts always add up to the gross amount.
 *
 * @param int<0, 100000000> $grossCents
 * @param int<0, 10000> $rateBasisPoints
 * @return array{net: int, vat: int}
 */
#[Ensures('$result["net"] + $result["vat"] === $grossCents')]
#[Ensures('$result["vat"] >= 0')]
public static function split(int $grossCents, int $rateBasisPoints): array
{
    $net = intdiv($grossCents * 10000, 10000 + $rateBasisPoints);

    return ['net' => $net, 'vat' => $grossCents - $net];
}
```

Computing both parts with a rounded-down division loses the remainder of each:

```php
/**
 * Computes both parts with a rounded-down division: each one loses the
 * remainder of its own division, so a cent can vanish.
 *
 * @param int<0, 100000000> $grossCents
 * @param int<0, 10000> $rateBasisPoints
 * @return array{net: int, vat: int}
 */
#[Ensures('$result["net"] + $result["vat"] === $grossCents')]
public static function splitBroken(int $grossCents, int $rateBasisPoints): array
{
    $net = intdiv($grossCents * 10000, 10000 + $rateBasisPoints);
    $vat = intdiv($grossCents * $rateBasisPoints, 10000 + $rateBasisPoints);

    return ['net' => $net, 'vat' => $vat];
}
```

```
VatSplit.php:40: Postcondition #[Ensures('$result["net"] + $result["vat"] === $grossCents')] can be violated.
Counterexample: $grossCents = 2, $rateBasisPoints = 1 => $result = ['net' => 1, 'vat' => 0] (return at line 46).
```

A shape can also be an input. The share of the VAT in a gross amount needs the amount not to be zero, which is a `#[Requires]` on the fields:

```php
/**
 * Share of the VAT in the gross amount, as a percentage rounded down.
 *
 * @param array{net: int<0, 100000000>, vat: int<0, 100000000>} $split
 */
#[Requires('$split["net"] + $split["vat"] > 0')]
#[Ensures('$result >= 0 && $result <= 100')]
public static function vatShare(array $split): int
{
    return intdiv($split['vat'] * 100, $split['net'] + $split['vat']);
}
```

A counterexample prints a shape as the PHP literal, with its keys in the order of the declared type: `['net' => 1, 'vat' => 0]`.
## Union types

A union is a value that is exactly one of several types, and the prover knows which one only after the code has told it. The members can be `int`, `float`, `string`, `bool`, `true`, `false`, enums and readonly data classes, with `null` on top: `int|float`, `float|string`, `int|false`, `Kg|Lb`, `int|string|null`. A union of one type is not a union: `'kg'|'g'|'lb'` is a `string` that must be one of three, `int<0, 10>|int<20, 30>` is an `int` that must be in one of two ranges, and `int|non-empty-string` keeps the fact on its string member. These facts are assumed on an input and checked on a result (`contracts.returnType`).

A union is accepted as a parameter, a return value, a property of a data class, an element of a list and a value of an [associative array](#associative-arrays), and it can be passed to and returned from a called method. A union that PHP converts by its native type needs the native type: `float|string` written only in PHPDoc is rejected, because PHP would not turn an `int` into a `float` there.

| Supported | Notes |
|---|---|
| `$a === $b`, `!==`, `match ($union)` | Identical members with identical values. `1 === 1.0` is false, as in PHP, and an `int\|float` compared with `===` against a `string` is rejected as always false. |
| `is_int($x)`, `is_float($x)`, `is_string($x)`, `is_bool($x)` | The condition narrows the variable to that member in the branch where it holds, and to the other members in the other branch. |
| `$x === false`, `$x === true`, `$x !== false`, `$x === null` | The same narrowing, for `int\|false`, `Kg\|Lb\|null` and the like. |
| `$x instanceof Kg` | On a union of data classes: narrows to that class. The members must be final, or the question must not depend on a subclass. |
| the places where a condition is read | `if`, an early `return`, `&&`, `\|\|`, `?:`, `match (true)` and, in a contract, `implies()` and `#[Requires]`, which narrows the body too. |
| `+`, `-`, `*`, unary `-`, `<`, `<=`, `>`, `>=` on `int\|float` | Member by member, with PHP's promotion: an `int` and an `int` stay an `int` and can overflow (`contracts.overflow`), anything with a `float` is a `float`. |
| `/` with a `float` operand, `sqrt()`, `floor()`, `abs()`, `is_nan()`, `is_finite()`, `is_infinite()`, `(string)`, `.` on `int\|string` | Member by member. `(int) $x` is checked for a value that cannot be converted, as on a plain float. |
| `is_numeric($x)` on an int, a float, a string, a bool or a union of them | An exact predicate: whitespace, signs, exponents and the other forms are those of PHP, compared with `is_numeric()` on a large corpus of strings. It tells nothing else about the value. |
| `in_array($x, $list, true)` with a union needle | One `===` per element, as for any value. |

Rejected, each with a message that says what to write instead:

| Rejected | Message |
|---|---|
| `(float) $rate`, `$rate * 2`, `$rate < 1` when `$rate` can be a string | `Expected a number (int or float) but got float\|string: its string member would be converted to a number, which is not supported: PHP's conversion of numeric strings (leading and trailing whitespace, exponents, '12abc' read as 12, rounding of the decimal digits) is not modelled. Convert the string where it enters the application, and give the verified method an int\|float parameter, such as normalizeRate(int\|float $rate).` |
| `$a == $b` on a union | `A value of type int\|string compared with == is compared with type juggling (1 == 1.0, "1e1" == "10"); use ===, which compares the type too.` |
| `min($a, $b)` of a union | `min() and max() are only supported on ints: PHP orders NaN and mixed int/float arguments in a way that is not modelled. Here check its type first with is_int($a); a union is otherwise supported as a parameter, a return value or a property, with === and match, and in operations that every one of its members supports.` |
| `'x' . $value` with a `float\|string` | `A value of type float\|string cannot be concatenated or interpolated: check its type first with is_string($value); a union is otherwise supported as a parameter, a return value or a property, with === and match, and in operations that every one of its members supports.` |
| `$cond ? $intOrFloat : 'x'` | `Branches have different types (int\|float and string).` A union always comes from a declaration, never from the branches. |
| `$mass->value` on a `Kg\|Lb` | `Property access ->value is not supported on a Kg\|Lb: check its class first, such as with $mass instanceof Kg.` |
| `$x instanceof Oz` when `Oz` is not a member | `Oz is not a member of the type Kg\|Lb, so $mass instanceof Oz is always false; remove the check.` |
| `$x = ...` of another member in a narrowed branch | `Variable $rate changes type from int\|float to float. Assign the narrowed value to a new variable, or return early.` |
| `int\|list<int>`, `int\|object`, `1.5`, `0.0\|1.0`, `literal-string` | `a union can hold int, float, string, bool, true, false, enums and readonly data classes, not list<int>.` A float literal type is not modelled either, and `literal-string` states where a string comes from, not what it holds. |

### Why a string is never converted to a number

`normalizeRate(float|string $rate)` that turns a string into a number is the natural way to write a rate that comes from a form. PHP's conversion has no exact counterpart in the prover: it accepts leading and trailing whitespace, exponents, and `'12abc'` with a warning, and it rounds the decimal digits to binary64 with the C library's `strtod`. A subset that was modelled exactly could not be established by any code that uses it, so the conversion is rejected, and the message says where the work belongs: convert at the boundary and give the verified method an `int|float`, as [`ExchangeRate.php`](../examples/RealWorld/ExchangeRate.php) does. The rejection is the `normalizeRate` row of [`Rejected.php`](../examples/Rejected.php). `is_numeric()` is accepted because it is only a question about the bytes, which is exact.

### Real union bugs

A rate that is given as an `int` or a `float` is turned into a `float` by narrowing the `int` member. Each member takes its own path, and the proof covers both:

```php
/**
 * A rate given as an int or a float. The member decides how it is converted, and both are exact.
 */
#[Requires('$rate > 0')]
#[Ensures('$result > 0.0')]
#[Ensures('implies(is_float($rate), $result === $rate)')]
public static function normalizeRate(int|float $rate): float
{
    if (is_int($rate)) {
        return (float) $rate;
    }
    return $rate;
}
```

Adding a margin of 0.5 to a rate looks like it always raises it. For a large float it does not: the spacing between two floats is wider than 0.5, so the sum is the same number. The prover finds one:

```php
#[Requires('is_float($rate) && is_finite($rate) && $rate > 0')]
#[Ensures('$result > $rate')]
public static function withMarginBroken(int|float $rate): float
{
    return $rate + 0.5;
}
```

```text
Postcondition #[Ensures('$result > $rate')] can be violated. Counterexample: $rate = 6.477610262505868E+224 => $result = 6.477610262505868E+224 (return at line 38).
```

The version with `>=` is proven for both members. A counterexample prints the member that the value has: `$rate = 1.5`, `$rate = 1`, `$rate = '1.5'`, `false`, so that `1` and `1.0` are told apart.

## Associative arrays

`array<string, V>` and `array<int, V>` are PHP arrays whose keys all have one type. The prover sees the keys **in insertion order**, a count, and one value for each key. The order is part of the value: `['a' => 1, 'b' => 2] === ['b' => 2, 'a' => 1]` is false in PHP, and it is false here. The order is also what a later support for `foreach` will iterate. The value type `V` is any single supported type, a union included, so `array<string, float|string>` works. Declare the arrays in the PHPDoc of a parameter, a return type or a property, next to the native `array`.

PHP converts keys, and the prover follows it exactly or rejects the key. A string key that looks like a decimal integer (`'1'`, `'-5'`, `'9223372036854775807'`) is stored as the int. `'01'`, `'-0'`, `'1.5'` and `'9223372036854775808'` stay strings. A bool, a float or `null` key is converted too. Reads are exact whatever keys the caller's array holds: an `array<string, V>` is not trusted to lack int keys, and the prover reads the int key `1` through the string `'1'`. What a key that cannot be int-like (`non-decimal-int-string`, a literal such as `'kg'` or `!is_numeric($key)`) buys is a write: it discharges `contracts.intKey`.

| Supported | Notes |
|---|---|
| a parameter, a return type or a property of type `array<string, V>`, `array<int, V>` | A range on the values is an assumption on an input and something the method must honour on a result. The keys may be `string`, `non-empty-string`, `non-decimal-int-string`, a union of string literals such as `'kg'\|'g'`, `int` or an `int` range. Values of `float` are not accepted as an input, as for lists. |
| `count($map)` | The number of keys. |
| `$map[$key]` | The value, with the proof obligation that the key exists: PHP warns and yields `null`, so a read that can miss is reported as [`contracts.undefinedKey`](writing-contracts.md#what-is-checked-automatically). `array_key_exists($key, $map)`, `isset($map[$key])`, an early `return` or a `#[Requires]` discharges it. |
| `isset($map[$key])`, `$map[$key] ?? $default`, `array_key_exists($key, $map)` | No warning and no obligation. A key that holds `null` behaves like a missing key for `isset` and `??`, as in PHP. |
| `in_array($x, $map, true)` | One `===` per value. |
| a literal `['kg' => 1.0, 'g' => 0.001]`, `[5 => 'a', 6 => 'b']` | The keys in the order written. A literal with string keys is converted to the map that the declared type asks for. |
| `$map[$key] = $value` on an array built in the method | A new key goes last, an existing key keeps its place, as in PHP. A string key that can be int-like is `contracts.intKey`. |
| `$a === $b` on two maps of ints, bools, strings, enum cases, unions of these and their nullable versions | The same count, the same keys in the same order, identical values. Between two inputs the proof can end `contracts.unknown`, which is never taken as a pass. |
| a class constant that holds an array, `self::FACTORS[$unit]` | A lookup table, read as the array PHP builds. See [Class constants](writing-contracts.md#class-constants-self-and-this). |

Rejected, each with a message that says what to write instead:

| Rejected | Message |
|---|---|
| `$map[] = $x` | `Appending ($rates[] = $value) to an array<string, int> is not supported: PHP appends at the next free int key, which depends on the history of the array. Write the key, $rates[$key] = $value.` |
| an `int` key on an `array<string, V>` | `The key of an array<string, int> must be a string, not an int: PHP converts '1' to the key 1, so mixing int and string keys is not modelled.` |
| a `string` key on an `array<int, V>` | `The key of an array<int, int> must be an int, not a string: PHP converts '1' to 1 but keeps '01', which is not modelled.` |
| a float, a bool or a `null` key | `A float key is not supported: PHP truncates it to an int, with a deprecation for a fractional part.`, `A bool key is not supported: PHP converts true to 1 and false to 0; write 1 or 0.` and `A null key is not supported: PHP uses '' for it, and PHP 8.5 deprecates it; write ''.` |
| `$map['5'] = $x` | `The key '5' is converted by PHP to the int key 5, so the array would not have only string keys: write a key that is not a decimal number.` |
| a literal with `'1'` as a key, with int and string keys together, or with a key twice | `The key '1' is converted by PHP to the int key 1: write the int 1, or a key that is not a decimal number.`, `An array literal with both int and string keys is not supported: declare array<string, V> or array<int, V>, and use keys of one type.` and `Key 1 appears twice in this array literal; PHP keeps the last value. Write it once.` |
| `array<int\|string, V>`, `array`, `array<mixed>` | `Type array<int\|string, int> is not supported in verified methods: declare the type of the keys, array<string, V> or array<int, V>.` |
| `array<string, list<int>>`, `list<array<string, int>>` | `Type array<string, list<int>> is not supported yet: an array of arrays is not modelled. Use an array of data classes or of array shapes.` |
| a write to a parameter, a property or a copy of one | `Writing to $rates, an array received from outside the method, is not supported: an element of it can be a PHP reference shared with the caller, and the write would change the caller's variable too. Build a new array in the method.` |
| `unset($map[$key])` | `unset() is not supported: removing a key is not modelled. Build the array without that key.` |
| `[...$map]` | `Only a list<T> can be spread in a list literal, not `$rates` (array<string, int>): PHP keeps the keys of other arrays, which are not 0..n-1. Spread a list, or build the array with its keys.` |
| `$a == $b`, `$a < $b` on maps | `Arrays compared with == are compared loosely, with type juggling on every element ([1] == [true], ['1e1'] == ['10']); use === on lists and maps, or compare the elements.` |
| a map `===` a list, or two maps of different types | `array<string, int> === list<int> is not supported: a list and an array with keys are identical only when both are empty. Compare a list with a list, or compare count() and the values you need.` |
| `foreach ($rates as $rate => $base)` over an `array<string, V>` whose keys are not `non-decimal-int-string` or string literals | `contracts.intKey`: `The keys of $rates can be strings that PHP stores as ints, such as '5', and foreach then gives $rate an int, not a string. Declare the keys non-decimal-int-string, or a union of string literals, or iterate the values only, with foreach ($rates as $base).` |

### Iterating a map

`foreach ($map as $value)` and `foreach ($map as $key => $value)` visit the keys in the order they were inserted, as PHP does, with the same bound as a loop over a list: `#[Requires('count($basesByRate) <= 4')]`, or the default of `contracts.loopUnroll`, and a `contracts.loopBound` obligation where the map can have more keys and the [proof for any length](writing-contracts.md#lists-of-any-length) fails. Rounding the VAT once per rate, then adding the amounts, is proven:

```php
/**
 * @param array<non-decimal-int-string, int<0, 100000000>> $basesByRate
 * @param array<non-decimal-int-string, int<0, 10000>> $bpByRate
 */
#[Requires('count($basesByRate) <= 4')]
#[Ensures('$result >= 0')]
public static function vatTotal(array $basesByRate, array $bpByRate): int
```

The key is where a string-keyed map differs from its PHPDoc type. PHP stores a string key such as `'5'` as the int `5`, and `foreach` gives it back as an int, so an `array<string, V>` may hand an int to `$key`. A loop that names the key proves that no key is such a string, and fails with `contracts.intKey` otherwise. Declare the keys `non-decimal-int-string`, which `'0.2'` and `'kg'` are, or a union of string literals, or iterate the values only. An `array<int, V>` has no such case.
### Real map bugs

A lookup by string key in a table of rates is proven when the `??` supplies the rate of an unknown country:

```php
/**
 * The ?? supplies the rate of a country the table does not list.
 *
 * @param array<string, int<0, 100000>> $rates Rate in cents by country code.
 */
#[Ensures('$result >= 0 && $result <= 100000')]
public static function rateFor(array $rates, string $country): int
{
    return $rates[$country] ?? self::DEFAULT_CENTS;
}
```

Without it, the first country that is missing breaks the rule, and the counterexample is the empty table:

```php
/**
 * Nothing guarantees that the country is in the table.
 *
 * @param array<string, int<0, 100000>> $rates Rate in cents by country code.
 */
#[Ensures('$result >= 0')]
public static function rateForBroken(array $rates, string $country): int
{
    return $rates[$country];
}
```

```text
`$rates[$country]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `array_key_exists($country, $rates)` or `isset($rates[$country])`, or state the range with #[Requires]. Counterexample: $rates = [], $country = '~'.
```

A unit conversion table is a constant array. The PHPDoc lists the units, and a unit that the table does not know is found:

```php
private const array FACTORS = ['g' => 0.001, 'kg' => 1.0, 'lb' => 0.45359237];
```

```php
/**
 * The PHPDoc lists a unit the table does not know, so the read can miss.
 *
 * @param 'g'|'kg'|'lb'|'oz' $unit
 */
#[Requires('is_finite($amount)')]
#[Ensures('implies($unit === "kg", $result === $amount)')]
public static function toKilogramsBroken(float $amount, string $unit): float
{
    return $amount * self::FACTORS[$unit];
}
```

```text
`self::FACTORS[$unit]` can read a key that does not exist: PHP raises the warning "Undefined array key" and yields null. Guard the read with `array_key_exists($unit, self::FACTORS)` or `isset(self::FACTORS[$unit])`, or state the range with #[Requires]. Counterexample: $amount = 5.0E-324, $unit = 'oz'.
```

The result of a conversion is an `array<string, float|string>`. Building it with literal keys is proven, with `count($result) === 3`, `is_float($result["kg"])` and `$result["unit"] === "kg"`. Writing a key that comes from a parameter is not, because the label can be `'0'`, which PHP stores as the int `0`:

```php
/**
 * The label may be "0": PHP stores the key "0" as the int 0, so the result is no longer an array<string, ...>.
 *
 * @return array<string, float|string>
 */
#[Pure]
public static function summaryBroken(float $kilograms, string $label): array
{
    $result = ['kg' => $kilograms, 'unit' => 'kg'];
    $result[$label] = $kilograms / 0.45359237;
    return $result;
}
```

```text
`$result[$label] = $kilograms / 0.45359237` can use a key that PHP converts to an int, such as '0': the array would then have an int key, not only string keys. Declare the key non-decimal-int-string, check it with `!is_numeric()`, or use literal keys. Counterexample: $kilograms = NAN, $label = '1'.
```

A counterexample prints a map as the PHP literal in its order, `['kg' => 1.0, 'g' => 0.001]` or `[5 => 'a', -1 => 'b']`, and a string key that is int-like as the int that PHP holds, `[1 => 'x']`, which is what `var_export()` shows. A map of more than ten entries is printed as `an array of 28224 entries starting with ['a' => 1, ...]`, with its first entry only, after a bounded re-run that looks for a shorter one.

# Writing contracts

## The attributes

```php
use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Pure;
use PhpstanContracts\Attribute\Requires;
use PhpstanContracts\Attribute\Throws;
```

| Attribute | Repeatable | Meaning |
|---|---|---|
| `#[Requires('expr')]` | yes | A precondition: the proof assumes it holds on entry. |
| `#[Ensures('expr')]` | yes | A postcondition: the proof shows it holds whenever the method returns. |
| `#[Pure]` | no | Opt the method in with no contract. Only the automatic safety checks run. |
| `#[Throws(E::class, when: 'expr')]` | yes | The method throws `E` exactly when `expr` holds on entry. Without `when`, it may throw `E` on any path. See [Exceptions](#exceptions). |

The argument must be a plain string literal holding exactly one PHP expression. The string is parsed, never executed. A syntax error is reported as `contracts.invalidContract` on the attribute's line.

Each `#[Ensures]` is a separate proof. If three fail you get three errors, each at its own attribute, each with its own counterexample.

## Where the input domain comes from

A proof is only as strong as the set of inputs it covers. The extension builds that set from three sources:

| Source | Example | Notes |
|---|---|---|
| Native type | `int`, `float`, `string`, `?int`, an enum, a data class | See [Supported types](types.md). `int` means the full 64-bit PHP range, `float` includes `NAN` and the infinities. |
| PHPDoc range | `@param int<1, 365> $nights`, `@var int<0, 100> $percent` on a property | Taken as an assumption. PHPStan itself enforces it at call sites, see below. |
| `#[Requires]` | `#[Requires('$depositCents <= $paidCents')]` | Best for relations between parameters. |

PHPStan already checks PHPDoc ranges for the callers it can analyse, which is why they are a sound thing to assume. A controller that passes plain `int` values to `Pagination::offset()` gets:

```
ListingController.php:13: Parameter #1 $page of static method PhpstanContracts\Examples\RealWorld\Pagination::offset() expects int<1, 1000000>, int given.
ListingController.php:13: Parameter #2 $perPage of static method PhpstanContracts\Examples\RealWorld\Pagination::offset() expects int<1, 1000>, int given.
```

The caller has to establish the range, by validating the input or by declaring it on its own parameters, before the proof's assumption is true in production.

Prefer a PHPDoc range for a plain bound on one parameter, and `#[Requires]` for anything that relates two parameters. Never leave an `int` unbounded when the body multiplies it: the prover will find the overflow (see [the rate limiter example](real-world-examples.md#7-rate-limiting-the-prover-refuses-to-guess-your-input-range)).

## The contract language

A contract is a PHP expression that evaluates to `bool`. Inside `#[Ensures]`, `$result` is the returned value. Parameters always denote their value **on entry**, even if the body reassigns them.

Available in contracts:

| Construct | Example |
|---|---|
| int, float, string, bool and `null` literals; `PHP_INT_MAX`, `PHP_INT_MIN`, `NAN`, `INF`, `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN` | `$result <= PHP_INT_MAX`, `$result === "EUR"` |
| `PHP_EOL`, `DIRECTORY_SEPARATOR`, `PATH_SEPARATOR`, `PHP_OS_FAMILY`, `PHP_SHLIB_SUFFIX`, proven for each system, see [Constants that depend on the platform](#constants-that-depend-on-the-platform) | `$result === $line . PHP_EOL`, `PHP_OS_FAMILY !== "Darwin"` |
| arithmetic `+ - * %`, unary `-` | `$result * 10000 - $net * $rate` |
| `/` on floats | `$total / 2.0` |
| `.` between strings and ints, interpolation, `(string)` of an int | `$result === $a . "/" . $b`, `$result === "Ships in $days days"` |
| `intdiv($a, $b)`, `min($a, $b)`, `max($a, $b)`, `abs($a)` | `abs($result - $x) <= 5000` |
| `strlen()`, `str_starts_with()`, `str_ends_with()`, `str_contains()` | `strlen($result) <= 20` |
| `floor()`, `ceil()`, `sqrt()`, `is_nan()`, `is_infinite()`, `is_finite()`, `(int)`, `(float)` | `is_finite($result)` |
| `round($x)`, `round($x, 2)`, when the code runs on PHP 8.3, 8.4 or 8.5, see [round()](types.md#round) | `$result === round($total, 2)` |
| comparisons `< <= > >= == === != !== <>` | `$result >= 0` |
| `&&`, `\|\|`, `!`, `and`, `or` | `$a > 0 && $b > 0` |
| `cond ? a : b` | `$flexible ? $paid : 0` |
| `match` | `match ($zone) { ... }` |
| `??`, `?->`, `isset()`, `is_null()` | `($customerPercent ?? 0)`, `$cart->coupon?->minimumCents` |
| enum cases, `->value`, `->name`, `::from()`, `::tryFrom()` | `$result === Currency::Usd`, `$result === $tier->value` |
| `self::` and `static::` for the class that declares the method | `$result === self::EndOfLife` |
| class constants holding an int, float, string, bool or enum case | `$result < ErpCode::RANGE_END`, `self::OFFSET + $webId` |
| class constants holding an array of them, read as a lookup table | `self::FACTORS[$unit] ?? 1.0`, `count(self::FACTORS)`, `isset(self::FACTORS[$unit])` |
| `$this` in a method of an enum or a readonly data class | `implies($this === StockStatus::InStock, $result)`, `$this->onHand` |
| property reads on a data class, `new` | `$result->totalCents`, `$cart->coupon->percent` |
| calls of methods that a verified body can call, see [Calling a method in a contract](#calling-a-method-in-a-contract) | `implies($this->isFinal(), !$result)`, `$result->rank() > $this->rank()` |
| `in_array($x, [a, b, c])`, `in_array($x, [a, b, c], true)` over a list literal or a class constant holding one | `in_array($this, [self::Administrator, self::Validator])` |
| `in_array($x, $list, true)` over a `list<T>` (a variable, a property or a call result) | `in_array($sku, $blockedSkus, true)` |
| `count($list)` | `count($result) <= count($amounts) + 1` |
| `array_sum($list)` over a `list<int>` | `array_sum($result) === $discountCents` |
| `$list[$i]` with an `int` index; the read must be proven to exist | `count($amounts) > 0 && $amounts[0] >= 0`, `$result[0] >= 0` |
| `isset($list[$i])`, `$list[$i] ?? $default` | `implies(isset($items[$i]), $result)` |
| `$map[$key]` on an `array<string, V>` or an `array<int, V>`; the read must be proven to exist | `array_key_exists("kg", $result) && $result["kg"] > 0.0` |
| `array_key_exists($key, $map)`, `isset($map[$key])`, `$map[$key] ?? $default`, `count($map)`, `in_array($x, $map, true)` | `$result === array_key_exists($country, $rates)`, `count($result) === 3` |
| `is_int()`, `is_float()`, `is_string()`, `is_bool()`, `=== false`, `=== true`, `instanceof` on a value of a union type | `implies(is_int($rate), $result === (float) $rate)`, `$result instanceof Kg` |
| `is_numeric($x)` on an int, a float, a string, a bool or a union of them | `!is_numeric($label)` |
| `$shape['key']` with a string literal key of the shape; write the key with double quotes inside the attribute | `$result["net"] + $result["vat"] === $grossCents` |
| list literals `[]`, `[$a, $b]`, `[...$list, $x]`, and shape literals `['net' => $n, 'vat' => $v]` | `$result === [1, 2]` |
| `===` and `!==` on two lists of ints, bools, strings or enum cases (or their nullable versions) | `$result === $items` |
| `implies($premise, $conclusion)`, contracts only | `implies($year % 400 === 0, $result)` |
| `all($list, fn (int $i): bool => ...)` and `count_if($list, fn (int $i): bool => ...)` over the keys of a list, contracts only, see [Conditions over every key of a list](#conditions-over-every-key-of-a-list) | `all($result, fn (int $i): bool => $result[$i] <= $lineTotals[$i])` |

PHP has no implication operator, so `implies($a, $b)` is provided. It means `!$a || $b`, and the conclusion is read under the premise: `implies($x !== null, $x > 0)` is accepted even when `$x` is nullable.

**Contract arithmetic on `int` is mathematical.** In a contract, `$a * $b` is the true product, with no 64-bit limit, as in Dafny or Why3. Only the method body is held to PHP's `int` range. This is what lets you write `$result * $perPage >= $totalItems` without worrying about the multiplication in the contract itself overflowing.

**`array_sum()` in a contract is mathematical too.** It is the true sum of the elements, with no 64-bit limit and no float: `array_sum($result) === $discountCents` says that the parts add up to the discount. In the body, `array_sum()` is PHP's, which becomes a float when a partial sum leaves the `int` range, so the extension checks that it does not (see [Loops](#loops)).

**Contract arithmetic on `float` is not.** A float expression in a contract is computed in IEEE 754, exactly as in the body, so `$result === $a + ($b + $c)` is a statement about rounding.

**Class names in strings.** A contract string cannot see the file's `use` statements. A short name such as `OrderStatus` is resolved first against the enums and data classes in the method signature, then against the method's namespace, then globally. Use a fully qualified name for anything else. `self` and `static` mean the class that declares the method, with the same rules as in the body (see [Class constants, `self` and `$this`](#class-constants-self-and-this)). A name that starts with `namespace\`, such as `namespace\OrderStatus`, means the class of the method's namespace and nothing else, as in PHP. `\self`, `\static` and `namespace\self` are refused, as PHP refuses them: write `self` or `static`.

**`$this` in a contract** is the object the method is called on. It cannot change during the call, so it means the same thing in `#[Requires]` and in `#[Ensures]`.

**Quotes.** The contract is a single-quoted PHP string, so write the string literals inside it with double quotes: `#[Ensures('$result === "EUR"')]`.

### Calling a method in a contract

A contract can call a method, so that a rule that the code already names is not written a second time:

```php
#[Requires('!$this->isFinal()')]
#[Ensures('$result->rank() === $this->rank() + 1')]
public function next(): self
```

The call is translated from the body of the method, exactly as a [call in a body](#calls-to-other-methods), with the same rules: the method that runs must be known (a static or private method, or one of an enum, a final class or a final method), its body must be in the supported subset, and it does not need a contract of its own. A private method can be called, since a contract is read in the class that declares the method.

- **The contract must have a value.** An overflow, a missing key or an unmet `#[Requires]` inside the called method is reported on the line of the contract, such as `The call to Stage::next() can violate its precondition ...`. Guard the call as in the body: `implies($x >= 0, self::half($x) <= $x)`. A method that can throw is refused.
- **An argument is a PHP value.** Contract arithmetic is mathematical, but not in what a call receives: `self::half($x + 1)` reports `contracts.overflow` when `$x + 1` can leave the `int` range.
- **A method cannot be called in its own contract.** `#[Ensures('$result === $this->rank()')]` on `rank()` is refused as recursive.
- **A loop in the called method** is unrolled up to its bound, and a method with such a contract is not proven for [lists of any length](#lists-of-any-length).

A postcondition that calls a helper says that the two agree. If the helper is wrong, both are: state what the helper returns in its own contract.

### Conditions over every key of a list

`all($list, fn (int $i): bool => condition)` holds when the condition holds at every key of the list, and `count_if($list, fn (int $i): bool => condition)` is the number of keys where it holds. They exist in contracts only, where PHP never runs them, and the arrow function takes the key, so that two lists can be compared position by position:

```php
#[Requires('count($lineTotals) <= 5')]
#[Ensures('count($result) === count($lineTotals)')]
#[Ensures('all($result, fn (int $i): bool => $result[$i] >= 0 && $result[$i] <= $lineTotals[$i])')]
public static function discountEachLine(array $lineTotals, int $percent): array
```

The keys are expanded one by one, like the iterations of a `foreach`: up to the bound of a `#[Requires('count($lineTotals) <= 5')]` on the list, or else the largest bound of the method, or else `contracts.loopUnroll`. The bound is never assumed: a `contracts.loopBound` obligation says that the list has no more elements, and where it could have more, the value of `all()` or `count_if()` is left unknown rather than taken from the first keys. A read inside the condition must be proven to exist, as everywhere: `$result[$i]` is, since `$i` is a key of `$result`, and `$lineTotals[$i]` needs `count($result) === count($lineTotals)` or a guard. A failing key is reported once, with the first key that fails.

The first argument must be a list, and the arrow function must take one parameter, the key, typed `int` or not typed. A list of `n` keys costs `n` copies of the condition, and nested calls multiply, within `contracts.maxLoopUnroll`.

## The supported PHP subset

The translator is a whitelist. A construct that is not listed is rejected with a message, never ignored. That is what keeps a verified method pure.

The messages in the tables below are real, with one abbreviation: most messages print a class by its fully qualified name, and a row that shows a short name, such as `Foo` or `CartLimits`, stands for it. The `Cannot instantiate ...` messages and the enum names that start a message, such as `Flag` or `Limit::tryFrom()`, are printed as shown.

### Types

`int`, `bool`, `float`, `string`, enums, readonly data classes, `list<T>`, array shapes with string keys, `array<string, V>` and `array<int, V>`, unions of these types (`int|float`, `float|string`, `int|false`), and a nullable version of each. A date (`DateTimeInterface` and its subclasses) is accepted as a parameter or a data class property, and only whether it is null can be read. An object shape such as `object{id: int, active: bool}` is accepted as an input, read only, see [Object shapes](types.md#object-shapes). See [Supported types](types.md) for what each can do.

An unsupported type reports `Type object is not supported in verified methods (supported: int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read).` on the parameter, or on the return type.

Variadic and by-reference parameters are rejected. A parameter named `$result` is rejected because the name is reserved for `#[Ensures]`.

A parameter that is `float` in PHPDoc only, such as an untyped `$x` or a `mixed $x` with `@param float $x`, is rejected: PHPStan lets a caller pass an `int` there, and PHP converts an `int` to a `float` by the native type only, so the `int` stays an `int`. The message is `Parameter $x has the PHPDoc type float but the native type mixed, which is what PHP converts its argument to: an int argument stays an int. Declare float in the signature.`

A contract on a method without a body, in an interface or on an abstract method, is rejected: there is nothing to verify, and the methods that implement it do not inherit the contract. The message is `Contracts on abstract and interface methods are not verified, and the methods that implement them do not inherit them: put the contract on each concrete method.` A contract on a property hook is rejected the same way, with `Contracts on property hooks are not verified: move the logic to a method and put the contract there.`

### Statements

| Supported | Notes |
|---|---|
| `$x = expr;` `$x += expr;` `$x -= expr;` `$x *= expr;` `$x .= expr;` `$x ??= expr;` | Local variables only. A variable keeps its type, except that a nullable variable can receive a value or `null`. |
| `$x++;` `++$x;` `$x--;` `--$x;` | As a statement, on an `int` or a `float` variable: the same as `$x += 1` or `$x -= 1`, with the same overflow check. Inside a larger expression (`$y = $x++`), it is rejected. |
| `if` / `elseif` / `else` | A variable assigned in only one branch is not usable after the `if`. Null checks narrow the types inside the branches. |
| `return expr;` | Early returns are fine. |
| `foreach ($list as $item)`, `foreach ($list as $i => $item)` | Over a `list<T>`, or an `array<string, V>` or `array<int, V>` in the order of its keys (see [Iterating a map](types.md#iterating-a-map)), by value. The body can hold everything above, `break`, `continue` and `return`. See [Loops](#loops). |
| `break;`, `continue;`, `break 2;`, `continue 2;` | A literal level that does not exceed the number of `foreach` around the statement. |
| `throw new E(...);`, `throw E::factory(...);`, and `throw` as a whole branch of `match`, `?:` or `??` whose value is returned or assigned | See [Exceptions](#exceptions). |

| Rejected | Message |
|---|---|
| `while`, `for`, `do` | `Only foreach over a list is supported: a while, do or for loop needs a termination argument, which is not supported yet. Iterate the list with foreach ($list as $i => $item), or read it with count($list) and $list[$i].` |
| `foreach ($list as &$item)`, `foreach ($list as $k => &$item)` | `foreach by reference (&$item) changes the list in place and leaves $item a reference to its last element, which is not modelled. Iterate by value and build a new list with $out[] = $value.` |
| `foreach ($list as [$a, $b])`, `foreach ($list as list($a, $b))` | `Destructuring in foreach is not supported: iterate with foreach ($list as $item) and read the elements, such as $item['net'].` |
| a key or a value of `foreach` that is not a local variable, such as `$this->x` | `The key and the value of a foreach must be local variables.` |
| the same variable as key and value | `The key and the value of this foreach are both $x; use two different variables.` |
| `foreach` over an array shape | `foreach over an array shape is not supported: its keys are not a list and its values can have different types. Read each key, such as $totals['net'].` |
| `foreach` over a nullable list | `foreach over $amounts, which may be null here: PHP warns "foreach() argument must be of type array|object" and skips the loop. Check it first with !== null.` |
| `foreach` over anything but a list or a map, such as a string | `foreach is only supported over a list<T> or an array<string, V> or array<int, V>, not over a string.` |
| `foreach` over `[]`, or over a variable that is always `[]` | `This list is always empty, so the loop never runs; remove the loop.` |
| `break 3;` with fewer loops around it, `continue 2;` in a single loop | `break 3 leaves more loops than enclose it here (1).` |
| `break $n;` | `break needs a literal level, such as break 2.` |
| `break 0;` | `break 0 is not valid: the level of break starts at 1.` |
| `break;` or `continue;` outside a `foreach` | `break is only supported inside a foreach.` |
| a `foreach` that would be unrolled more than `contracts.maxLoopUnroll` times | `This foreach would be unrolled 500 times, more than contracts.maxLoopUnroll (100). Bound the list more tightly with #[Requires], or raise contracts.maxLoopUnroll.` |
| nested `foreach` whose product of bounds exceeds `contracts.maxLoopUnroll` | `These nested loops would be unrolled 20 × 20 = 400 times, more than contracts.maxLoopUnroll (100). Bound the lists more tightly with #[Requires], extract the inner loop into a smaller method of this file, or raise contracts.maxLoopUnroll.` |
| a variable first assigned in the loop and read after it | `Variable $seen is not defined at this point.` (the list can be empty, and the loop then never runs) |
| `array_sum()` of a `list<float>` | `array_sum() of a list<float> is not supported: it returns the int 0 for an empty list and a float otherwise. Add the elements in a foreach, starting from 0.0.` |
| `array_sum()` of any other list, such as `list<?int>` or `list<bool>`, or of a shape | `array_sum() is only supported on a list<int>: PHP converts null, bools and numeric strings to numbers, which is not modelled. Add the elements in a foreach.` |
| `switch` | `switch is not supported; use match.` |
| `try` / `catch` | `try/catch is not supported: verified methods must not rely on exceptions.` |
| `throw` inside an operation or a condition | `throw is only supported as a statement, or as a whole branch of match, ?: or ?? whose value is returned or assigned.` |
| `yield` or `yield from` anywhere in the body, even where no path reaches it | `Generators are not supported: a yield anywhere in the body, even in unreachable code, makes the method return a Generator.` |
| `throw $exception`, or any expression that is neither `new` nor a static call | ``Only `throw new Exception(...)` and `throw Exception::factory(...)` with a static factory are supported: the exception must be built where it is thrown, not taken from a variable or another expression.`` |
| `throw $factory->make()` | ``throw of the result of a method call is not supported: the class of the object is not known here. Use a static factory, `throw Exception::factory(...)`, or `throw new Exception(...)`.`` |
| `throw $class::make()`, `throw E::$method()` | ``The class and the method of an exception factory must be written by name: `throw $class::make()` and `throw Exception::$method()` are not supported.`` |
| `throw new $class(...)`, an anonymous class | ``The class of a thrown exception must be written by name: `new $class(...)` and anonymous classes are not supported.`` |
| `throw E::factory()` where `factory()` is not static | ``FactoryRangeException::instance() is not a static method, so it needs an object that is not known here. Make it static, or build the exception with `new`.`` |
| `throw E::factory()` where `factory()` is abstract, or declared on an interface | `FactoryRangeException::make() is abstract, so the body that runs is not known here. Call a concrete factory, or build the exception with `new`.` |
| `throw E::factory()` where `factory()` is private or protected and out of reach | `FactoryRangeException::hidden() is not accessible here.` |
| `throw E::factory()` where the method does not exist | `FactoryRangeException has no method missing().` |
| a factory with no native return type, or one that returns an interface, a union, a nullable type or `never` | `FactoryRangeException::noType() returns no declared type, which is not a single exception class. Declare the exception class, `self` or `static` as its native return type (an interface, a union, a nullable type, `never` and a missing type are not supported).` |
| a factory that returns a class that is not an exception | `FactoryRangeException::notAnException() returns stdClass, which is not an exception class: declare a class that implements Throwable as its native return type.` |
| a factory whose return class is not final, with a `#[Throws]` that has a `when` condition on a subclass | `FactoryBaseException::make() returns FactoryBaseException, which is not final: the object can be an instance of a subclass, and a #[Throws] with a `when` condition on FactorySpecificException depends on the class. Make FactoryBaseException final, or declare a final class as the return type.` |
| a factory that carries `#[Requires]`, `#[Throws]` or `#[\Deprecated]` | `FactoryContractException::guarded() carries #[Requires]: the body of an exception factory is not inspected, so a precondition would not be checked at this call, and a factory that throws or triggers a deprecation does not return the exception that the proof assumes. Build the exception with `new`, or remove the attribute.` |
| an argument of a factory that does not fit its parameter | `Argument $value of FactoryRangeException::atLeast() is float, but the parameter is int.` |
| an exception class with its own constructor | `Cannot throw InvalidWebId: its constructor is not the one of Exception or Error, so it can run code that is not verified.` |
| `$x++` on a string, null or bool variable (`"a"++` is `"b"`, not `"a" + 1`) | `Increment and decrement are only supported on an int or a float variable, not on a string.` |
| a call as a statement, such as `strlen($x);` (a function outside the subset, such as `usort()`, gets its own message) | `A call whose result is not used is not supported as a statement: in a verified method it can only compute a value. Assign its result, or remove the call.` |
| `echo`, `global`, `static`, `unset` | `Side effects and global or static state are forbidden in verified methods.` |
| assignment to a property or a variable variable | `Only assignments to local variables are allowed (no property, array or dynamic writes); appending is supported on a list built in the method ($list = []; $list[] = $value), or write $list = [...$list, $value].` |
| `$list[$i] = $x`, `$list[$i] += $x` | `Only appending to a list ($list[] = $value) is supported: writing $list[$i] can add a key out of order, which turns the list into another kind of array.` |
| `$shape['key'] = $x`, `$map[$key] = $x` where the array is a parameter, a property or a copy of one | `Writing to $totals, an array received from outside the method, is not supported: an element of it can be a PHP reference shared with the caller, and the write would change the caller's variable too. Build a new array in the method.` |
| `$shape['key'] = $x` on a shape that is not exactly one literal (a ternary of two literals, for example) | `Writing to an array shape is not supported: build a new shape literal, such as ['net' => $net, 'vat' => $vat].` |
| `$map[] = $x` on an array with keys built in the method | `Appending ($counts[] = $value) to an array<string, int> is not supported: PHP appends at the next free int key, which depends on the history of the array. Write the key, $counts[$key] = $value.` |
| `$counts[$id] = $x` on an `array<string, V>`, or `$counts[$name] = $x` on an `array<int, V>` | `The key of an array<string, int> must be a string, not an int: PHP converts '1' to the key 1, so mixing int and string keys is not modelled.` |
| `$counts['5'] = $x`, a literal string key that PHP turns into an int | `The key '5' is converted by PHP to the int key 5: write the int 5, or a key that is not a decimal number.` |
| `$a[$i][$j] = $x`, `$a[$i][] = $x` | `Nested writes such as $a[$i][$j] = ... are not supported: only appending to a local list variable ($list[] = $value) is.` |
| `$items[] = $x` where `$items` is a parameter, or a copy of one | `Appending to $items, a list received from outside the method, is not supported: PHP appends at the array's next free key, which can be past count($items) after an unset() by the caller, so the result may not be a list. Write $items = [...$items, $value] instead, which always builds a list.` |
| `$l[] = $x` on a variable that is not defined yet | `Appending to $missing, which is not defined at this point, would create an array; start with $missing = [].` |
| `$shape[] = $x` | `Appending to an array shape is not supported: build a new shape literal.` |
| `[$a, $b] = $list`, `list($a, $b) = $list` | `Destructuring ([$a, $b] = ...) is not supported: read the elements with $list[0] and $list[1], or with their key, such as $shape['net'].` |
| `unset($list[$i])`, `unset($map[$key])` | `unset() is not supported: removing a key is not modelled. Build the array without that key.` |
| a bare `return;` | `A bare return is not supported: verified methods must return a value.` |
| a variable that changes type | `Variable $x changes type from int to bool.` |
| `$x = null;` for a variable that receives no other value, see [Nullable types](types.md#nullable-values) | `Cannot infer a type for $x from null; assign a value of the type it will hold, or give a nullable parameter.` |
| a variable read before it is defined on every path | `Variable $x is not defined at this point.` |

### Expressions

Everything in the table in [the contract language](#the-contract-language) works in the body too, except `implies()`. These are rejected:

| Rejected | Message |
|---|---|
| `$a < $b` on two strings | `Strings cannot be ordered with <: PHP compares two strings as numbers when both look like numbers, and byte by byte otherwise, which is not modelled. Compare ints instead, such as timestamps for dates or the position of a value in a list.` |
| `$a / $b` on two ints | `The "/" operator on two ints yields an int when the division is exact and a float otherwise, which is not modelled: use intdiv() for a whole quotient, cast it at once, as in (int) ceil($a / $b) or (int) floor($a / $b), to round it, or convert one operand, as in (float) $a / $b, for a ratio.` |
| `$a ** $b`, `<=>`, bitwise operators | `Operator "**" is not part of the verified subset.` |
| `$a ?: $b` | `The short ternary "?:" relies on truthiness; write the condition explicitly.` |
| `if ($x)` on a float, a string, a nullable value or a union (in the body, an `int` is accepted: it is true when it is not `0`) | `Expected a bool expression but got ?int (implicit truthiness is not supported).` |
| `$x == null`, `$a == 'x'` on strings | `Comparing with null using == is true for 0, "" and false; use === null.` and `Strings compared with == are compared numerically when both look like numbers; use ===.` |
| `$int === 1.0` | `int === float is always false in PHP; the operands have different types.` |
| `$a === $b` on two objects | `Objects are compared by identity with ===; compare their fields instead.` |
| `$rate * 2`, `(float) $rate`, `$rate < 1` on a union that has a string member | `Expected a number (int or float) but got float\|string: its string member would be converted to a number, which is not supported: ...` Convert the string where it enters the application and take an `int\|float`. See [Union types](types.md#why-a-string-is-never-converted-to-a-number). |
| `$a == $b` on a union | `A value of type int\|string compared with == is compared with type juggling (1 == 1.0, "1e1" == "10"); use ===, which compares the type too.` |
| `(bool)`, `(array)` casts | `Only (int), (float) and (string) casts are supported.` |
| a float or a bool in `.` or in an interpolation | `Converting a float to a string is not supported: only strings and ints can be concatenated or interpolated.` |
| `(string)` of a float, a bool or a nullable value | `(string) of a float is not supported: only ints and strings are converted.` |
| `min()` or `max()` on floats | `min() and max() are only supported on ints: PHP orders NaN and mixed int/float arguments in a way that is not modelled.` |
| any function other than those listed, such as `fmod()` | `Call to fmod() is not part of the verified subset: purity cannot be established.` |
| `round()` with a rounding mode other than the default | ``The rounding mode `PHP_ROUND_HALF_EVEN` of round() is not supported: only the default mode, half away from zero, is modelled. Leave the mode out, or write PHP_ROUND_HALF_UP or RoundingMode::HalfAwayFromZero.`` |
| `round($x, $places)` with a precision that is not an integer literal from 0 to 15, or above 7 when the code can run on PHP 8.3 | ``The precision of round() must be an integer literal from 0 to 15, not `$places`.`` |
| `round()` in code that can run on a PHP version other than 8.3, 8.4 and 8.5, or with no upper bound | `round() is only supported when the code runs on PHP 8.3, 8.4 or 8.5, whose round() the extension reproduces release by release: ...` (see [round()](types.md#round)) |
| an unqualified call to a supported function, such as `abs()` or `in_array()`, in a namespace that declares a function of that name | `Call to PhpstanContracts\Tests\Fixtures\Shadowing\abs() is not part of the verified subset: purity cannot be established.` |
| an unqualified supported constant, such as `PHP_INT_MAX`, `NAN` or `PHP_EOL`, in a namespace that declares a constant of that name | `Constant PhpstanContracts\Tests\Fixtures\Shadowing\PHP_INT_MAX is not part of the verified subset: PHP reads it instead of the built-in constant. Write \PHP_INT_MAX to read the built-in constant.` |
| a name that no constant has, including a supported one written in another case, such as `php_int_max` | `Constant php_int_max is not part of the verified subset: no constant of that name is known. Fix the name: constant names are case-sensitive, except true, false and null.` |
| any other constant of PHP or of an extension, such as `E_ERROR` | `Constant E_ERROR is not part of the verified subset (supported in a verified method and its contracts: true, false, null, PHP_INT_MAX, PHP_INT_MIN, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, PHP_FLOAT_MIN, NAN, INF, and PHP_EOL, DIRECTORY_SEPARATOR, PATH_SEPARATOR, PHP_OS_FAMILY and PHP_SHLIB_SUFFIX, which are proven for each system of contracts.platforms; PHP_INT_SIZE, PHP_FLOAT_DIG and the M_* math constants through a class constant). Its value can differ between PHP versions, systems or installations. Read it where the code runs and pass it in as a parameter, or compare with the constant outside the verified method.` |
| `PHP_OS`, which is the name of the system PHP was compiled on | `Constant PHP_OS is not part of the verified subset: it is the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: it is 'Linux', 'Darwin' or 'Windows' on the systems the proofs cover.` |
| a constant that depends on how PHP is started, on its version or on how it was built and installed, such as `PHP_SAPI`, `PHP_VERSION` or `PHP_BINDIR` | `Constant PHP_VERSION is not part of the verified subset: it depends on the PHP version that runs the code, and the extension does not tell PHP versions apart. Read the value where the code runs and pass it in as a parameter, instead of writing it in the verified code.` The other two give the same last sentence, after `it depends on how PHP is started (from the command line, by PHP-FPM, by a web server module), not on the system.` and `it depends on how PHP was built and installed on the machine that runs the code.` |
| `PHP_INT_SIZE`, `PHP_FLOAT_DIG` or an `M_*` constant such as `M_PI`, read directly | `Constant M_PI can be read in a verified method or a contract only through a class constant. Declare private const PI = M_PI; and read self::PI.` The name of the class constant is the one of the constant without its `M_` or `PHP_` (`INT_SIZE` for `PHP_INT_SIZE`), and `M_1_PI` keeps its own name, because a constant name cannot start with a digit. |
| a global constant that your own code declares | `Constant PhpstanContracts\Tests\Fixtures\SEVEN is not part of the verified subset: it is a global constant, and PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.` |
| a name with a namespace in front of a constant that PHP has, such as `\Nope\PHP_EOL` | `Constant Nope\PHP_EOL is not part of the verified subset: it is not the built-in constant PHP_EOL. PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \PHP_EOL to read the built-in constant.` When the built-in constant is itself refused in a body, the message ends with `Writing \PHP_INT_SIZE would read the built-in constant, which is refused too:` and the reason and advice of that constant. |
| `namespace\true`, `namespace\null` or `namespace\PHP_INT_MAX` in a contract, in a namespace | `Constant PhpstanContracts\Tests\Fixtures\RelativeNames\true is not part of the verified subset: it is not the built-in constant true. PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write true to read the built-in constant.` For a function, `Call to PhpstanContracts\Tests\Fixtures\RelativeNames\strlen() is not part of the verified subset: purity cannot be established.` |
| `namespace\Lim` in a contract, when the namespace has no class `Lim`, and `\self`, `\static` or `namespace\self` | `Cannot resolve class PhpstanContracts\Tests\Fixtures\RelativeNames\Lim; write its fully qualified name.` and `'\self' is an invalid class name, which PHP refuses to compile; write self.` |
| `Enum::cases()` or another method that PHP provides | `PhpstanContracts\Examples\RealWorld\ShippingZone::cases() is built into PHP, so there is no body to translate; write the cases you need as a list, such as [ShippingZone::Domestic, ShippingZone::Europe, ...].` (see [Calls to other methods](#calls-to-other-methods)) |
| a chain of more than 16 nested calls | `The call to PhpstanContracts\Tests\Fixtures\CrossFile\Chain::depth1() cannot be verified: the chain of calls ... is deeper than 16 calls, the limit for translating the body of each called method in place. Call a method with a shorter chain of calls, or split the rule into smaller verified methods.` |
| more than 256 bodies translated for one verified method | `... would translate more than 256 bodies of called methods, counting a method once per call that reaches it (...). Split the rule into smaller verified methods, or call fewer helpers from it.` |
| a call that can throw, anywhere but the whole value of a return or an assignment | `The call to PhpstanContracts\Tests\Fixtures\CrossFile\WebId::from() can throw, which is only supported where the call is the whole value of a return or an assignment: assign its result to a variable first, such as $value = WebId::from($id);` |
| a call that PHP binds at runtime to a method a subclass can override | `PhpstanContracts\Tests\Fixtures\OpenShape::sides() can be overridden: PhpstanContracts\Tests\Fixtures\OpenShape is not final, so a subclass can replace the method. Make the class or the method final, or the method private.` |
| `static::k()` on a class that is not final, for a method that is not final, private or not | `PhpstanContracts\Tests\Fixtures\ShadowParent::k() can be overridden: PhpstanContracts\Tests\Fixtures\ShadowParent is not final, so a subclass can declare its own k(), which static:: calls instead, even though this one is private. Use self::, or make the class or the method final.` |
| a called method whose parameter has no native type | `Parameter $value of PhpstanContracts\Tests\Fixtures\CallFixture::isOne() has no native type, so PHP passes its argument as it is; declare the type in the signature.` |
| a called method whose parameter has a native type that does not match its PHPDoc type | `Parameter $value of PhpstanContracts\Tests\Fixtures\CallFixture::isOneOfMixed() has the native type mixed, which is what PHP converts its argument to, but the PHPDoc type float; make them agree.` |
| a called method marked `#[\Deprecated]` | `PhpstanContracts\Tests\Fixtures\CallFixture::deprecated() is #[\Deprecated]: calling it triggers E_USER_DEPRECATED, which runs the error handler.` |
| a recursive call | `Recursive calls are not supported: Tree::depth() is already being translated.` |
| a call to, or `new` of, a class declared more than once in its file under conditions, such as both branches of `if (PHP_VERSION_ID < 80300)`, or of a class one of whose parents, interfaces or traits is: PHPStan reflects the first declaration, PHP runs the one the condition picks. A class declared once, even inside an `if`, is accepted | `PhpstanContracts\Tests\Fixtures\CrossFile\Twice::value() cannot be verified: PhpstanContracts\Tests\Fixtures\CrossFile\Twice is declared more than once in .../Twice.php, under conditions that only running the file decides, so the body that runs is not known. Call a method of a class declared once.` For `new`: `Cannot instantiate TwiceData: it is declared more than once in .../Twice.php, under conditions that only running the file decides, so the constructor that runs is not known. Build a class declared once.` Through a parent: `... TwiceKid, through which it is called, is declared more than once in ...` and `Cannot instantiate TwiceLeaf: its parent class TwiceMiddle is declared more than once in ...` |
| a call in a contract of a method that can throw | `The call to Quantity::strictlyPositive() cannot be verified: throw is not supported in a method that a contract calls: the contract would have no value on that path.` |
| a method call on anything but an enum case or a data object | `Method calls are only supported on enums and data classes, not on a string.` |
| `new` on a class that is not a plain data class | `Cannot instantiate Percentage: its constructor contains logic, which is not verified.` |
| `new` on a class whose constructor is private or protected and not accessible from the verified method | `Cannot instantiate Sealed: its constructor is not accessible here.` |
| `new` on a class whose constructor is marked `#[\Deprecated]` | `Cannot instantiate OldStyle: its constructor is #[\Deprecated], and calling it triggers E_USER_DEPRECATED, which runs the error handler.` |
| `new` on a class with a destructor, its own or inherited | `Cannot instantiate Noisy: its destructor runs code that is not verified.` |
| `$this` in a class with an instance property, of any visibility, inherited or from a trait | `Object state ($this) is only part of the verified subset in enums, readonly data classes and classes without instance properties. Class App\Counter has the instance property $count, so $this has state.`, followed by `It cannot be modelled as data:` and the reason, which starts with `Type App\Counter is not supported: ...` and then names the property, such as `Property App\Counter::$count must be public and readonly` |
| `$this` compared, read for a property or used as a value in a class without instance properties | `Class App\Guard has no instance property, so $this has no state to model: use it only as the receiver of a call, such as $this->helper(). Comparing it, passing it as an argument and reading a property of it are not supported.` |
| `$this` passed as an argument, such as `self::measure($this)` | `Type App\Guard is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. App\Guard has no properties to model.`, because the parameter has the type of a class without state |
| `$this->helper()` in a class that is not final, where `helper()` is neither `final` nor `private` | `App\Guard::helper() can be overridden: App\Guard is not final, so a subclass can replace the method. Make the class or the method final, or the method private.` |
| reading a property that is not `public readonly`, or whose type is not supported | `Property Foo::$state must be public and readonly: only immutable data classes are supported.` |
| a parameter or a property whose type is a class that has no property that can be modelled | `Type Counter is not supported: the supported types are int, bool, float, string, enums, readonly data classes, lists, array shapes with string keys, array<string, V>, array<int, V>, unions of these types, nullable versions of these, and, as inputs, object shapes and dates, of which only whether they are null and their order are read. Property Counter::$count must be public and readonly: only immutable data classes are supported.` For a data class, the `public readonly` properties of an unsupported type come first, with their type and reason, see [Readonly data classes](types.md#readonly-data-classes). |
| reading a `public readonly` property that is not promoted by the constructor | `Property PhpstanContracts\Tests\Fixtures\LazyInit::$x may be uninitialized: only the properties promoted by the constructor are known to be set in every object.` |
| reading a promoted property of a class that is not final and whose constructor is not final | `Property PhpstanContracts\Tests\Fixtures\OpenPoint::$x may be uninitialized: PhpstanContracts\Tests\Fixtures\OpenPoint is not final and neither is its constructor, so a subclass constructor can skip the one that sets it. Make the class or the constructor final.` |
| reading a property promoted by the constructor of a parent class, in a class that declares its own constructor | `Property PhpstanContracts\Tests\Fixtures\Origin::$x may be uninitialized: it is promoted by the constructor of PhpstanContracts\Tests\Fixtures\OpenPoint, which the constructor of PhpstanContracts\Tests\Fixtures\Origin does not have to call.` |
| reading a property that is `float` in PHPDoc only | `Property PhpstanContracts\Tests\Fixtures\MixedMeasure::$amount cannot be read in a verified method: its PHPDoc type is float but its native type is mixed, so an int assigned to it stays an int. Declare float natively.` When it is the only property of its class, the class is rejected as a type and the message starts with `Type PhpstanContracts\Tests\Fixtures\MixedMeasure is not supported: ...` and then lists it, see [Readonly data classes](types.md#readonly-data-classes). |
| `$c->x` in a class that declares a private `$x`, on an instance of a subclass that declares its own `$x` | `From PhpstanContracts\Tests\Fixtures\PropertyShadowParent, $c->x reads the private property PhpstanContracts\Tests\Fixtures\PropertyShadowParent::$x, not PhpstanContracts\Tests\Fixtures\PropertyShadowChild::$x: PHP picks the private property of the calling class. Rename one of the two properties.` |
| `static::LIMIT` on a class that is not final, for a constant that is not final | `static::LIMIT is late bound: a subclass of CartLimits can override the constant. Use self::LIMIT, or make the class or the constant final.` |
| `static::` for anything else on a class that is not final, such as `new static()` | `static:: is late bound and CartLimits is not final, so a subclass can change what it refers to; use self:: or make the class final.` |
| `parent::` | `parent:: is not supported; write the name of the parent class.` |
| a constant holding an array of arrays or of anything but scalars and enum cases | `An element of Rules::NESTED is an array: only a table of ints, floats, strings, bools, null or enum cases is supported, not a table of arrays.` |
| a private or protected constant that the class under verification cannot read | `Constant Foo::SECRET is not accessible here.` |
| a constant or an enum case marked `#[\Deprecated]`, or a constant whose initializer reads one | `Constant PhpstanContracts\Tests\Fixtures\DeprecatedLimits::LIMIT is deprecated: reading it triggers a deprecation notice, which runs the error handler. Read a constant that is not deprecated, or write its value as a literal.` and `Enum case PhpstanContracts\Tests\Fixtures\Mode::Legacy is deprecated: ... Use a case that is not deprecated.` |
| a constant, or a string backing value, whose initializer turns a float into a string, such as `'v' . (0.1 + 0.2)`, or orders a float and a string that is not numeric, such as `(0.1 + 0.2) < '0.3!'` (also `<=`, `>`, `>=`, `<=>`) | `The initializer of PhpstanContracts\Tests\Fixtures\ConstantInitializers::LABEL converts a float to a string, whose digits depend on the precision ini setting, which is not modelled. Write the string as a literal.` |
| a constant, or a backing value, whose initializer converts a float to an int implicitly: a float operand of `\|`, `&`, `^`, `~`, `<<`, `>>` or `%`, or a float array key or offset, such as `1.5 \| 0` or `self::NAMES[1.5]` | `The initializer of PhpstanContracts\Tests\Fixtures\ConstantInitializers::MASKED converts a float to an int implicitly (a float operand of %, a bitwise operator or a shift, or a float array key or offset), which runs the error handler unless the float holds an integer in the range of int. Write an int.` |
| a constant initializer that reads a global constant other than `true`, `false`, `null`, `PHP_INT_MAX`, `PHP_INT_MIN`, `PHP_INT_SIZE`, `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN`, `PHP_FLOAT_DIG`, `NAN`, `INF`, the `M_*` math constants (`M_PI`, `M_E`, `M_SQRT2`, ...) and `PHP_EOL`, `DIRECTORY_SEPARATOR`, `PATH_SEPARATOR`, `PHP_OS_FAMILY` and `PHP_SHLIB_SUFFIX` (proven with the value of each system of `contracts.platforms`), such as `public const LABEL = PRINTED;` | `The initializer of PhpstanContracts\Tests\Fixtures\GlobalConstantInitializers::WEEK reads the global constant PhpstanContracts\Tests\Fixtures\SEVEN, which is not part of the verified subset: PHP defines a global constant only when the file that declares it has run, and define() can compute its value at run time. Move the value into a class constant and read that one.` A built-in constant whose value depends on how PHP was built, installed or started, or on its version, such as `PHP_OS`, `PHP_SAPI` or `PHP_VERSION`, is rejected too, with a message that says what to write instead. |
| a constant initializer, a backing value or a global `const` whose name ends in a supported constant but is qualified, relative or imported, such as `Sub\PHP_INT_MAX`, `\App\M_PI`, `\App\PHP_EOL`, `namespace\NAN`, or `INF` after `use const App\INF;` (PHP reads the constant of that namespace, with no fallback to the built-in one) | `The initializer of PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeQualifiedUndefined::FULLY reads the constant Nope\PHP_INT_MAX, which is not the built-in constant PHP_INT_MAX: PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it. Write \PHP_INT_MAX to read the built-in constant.` When the namespace declares it, the message is the one for a global constant above. `use const PHP_INT_MAX as BIG;` reads the built-in constant and is accepted. |
| `from()`, `tryFrom()` or `->value` of a backed enum with a backing value that the extension cannot evaluate, such as `case Os = PHP_OS;` | `SystemName::tryFrom() is not supported: Enum PhpstanContracts\Tests\Fixtures\SystemName evaluates all its cases and constants when one is read, and its case Os is refused: The value of case PhpstanContracts\Tests\Fixtures\SystemName::Os reads PHP_OS, the name of the system PHP was compiled on, which is not always the system the code runs on. Compare PHP_OS_FAMILY instead: ...` |
| a read of a case, of a constant, or `from()`, `tryFrom()`, of a backed enum when another case or constant of that enum (also one it inherits from an interface or a trait) has an initializer that is refused, such as one reading a missing key or a deprecated constant | `Enum PhpstanContracts\Tests\Fixtures\ConstantTablesFoldingReadConst evaluates all its cases and constants when one is read, and its case A is refused: The value of case PhpstanContracts\Tests\Fixtures\ConstantTablesFoldingReadConst::A reads the key 0 of an array that does not have it: PHP raises the warning "Undefined array key" and uses null. Fix the key, or write ?? and a default.` |
| an initializer outside what the extension evaluates, such as a cast, `::class`, a magic constant or a function call | `The initializer of {Class}::{NAME} uses a cast, which the extension cannot evaluate. Write the value as a literal, or with the operators listed in Class constants.` |
| an initializer PHP fails on: a missing key, a division or modulo by zero, a negative shift, a typed constant whose value does not fit (an int fits `float` and becomes a float), a case of the wrong type or with the value of another case | `Constant PhpstanContracts\Tests\Fixtures\ConstantTablesTypesTyped::TYPED is declared int but its value is 'str': PHP throws a TypeError when it evaluates it, and stops the whole file with a fatal error when it computes the value while compiling. Fix the declared type or the value.` |
| `new` of a class one of whose constants or property defaults (its own, its parents', interfaces' or traits') is refused | `Cannot instantiate CeD2: PHP evaluates every constant and property default of PhpstanContracts\Tests\Fixtures\CeD2, its parents, interfaces and traits when it creates an object, and Constant PhpstanContracts\Tests\Fixtures\CeD2::B is declared int but its value is 'str': ...` |
| a read, `new` or static call of a class whose file PHP can stop while it compiles it: a typed constant, property or parameter default that does not fit, an array literal with an array as a key or a spread of something else than an array, a constant expression PHP rejects (such as `[1, 2][]`, `1 \|> 'abs'`, `parent::class` in a class without a parent, or `#[Attr(...$args)]`), a `declare` other than `declare(strict_types=0);` or `declare(strict_types=1);` among the statements that open the file, a `\u{` escape without hex digits | `PHP compiles the whole file that declares PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeLz when it loads that class, and part of that file is refused: Constant PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeLz::B is declared int but its value is 'str': ...` |
| the same when a `use` of that file imports a name the file also declares, such as `use const App\Other\LIMIT;` next to `const LIMIT = 5;`, or imports a class under a reserved name such as `int` | `... part of that file is refused: The import of PhpstanContracts\Tests\Fixtures\Other\CE_IN_USE on line 7 as CE_IN_USE names the constant PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CE_IN_USE that the file declares on line 10, so PHP stops the whole file with a fatal error: the name is already in use. Rename the import or the declaration.` Names that differ only in case, or an import and a declaration in different `namespace` blocks, are refused too. |
| the same when that file declares a name PHP already has when it includes the file: a class-like, a function or a global constant named like one built into PHP or an extension (such as `class Directory`, `interface countable` or `const PHP_EOL` outside a namespace), one the file declares twice (class-like and function names in any case, a constant in `namespace` blocks that differ only in case), a class-like named like a reserved type such as `mixed`, or a constant named `true`, `false` or `null` | `... part of that file is refused: The class Directory on line 17 has the name of the class-like Directory, which is built into PHP, so PHP stops the whole file with a fatal error when it declares it. Rename it, or declare it in a namespace.` For a global constant the message says that PHP raises the warning "Constant ... already defined" through the error handler each time it includes the file. |
| the same when that file runs code when PHP includes it: a top-level statement other than a declaration (such as `if`, `define()` or `throw`), or a global `const` the extension cannot evaluate | `... part of that file is refused: The statement on line 7 runs when PHP includes the file, and the extension does not evaluate statements: it can throw, run the error handler, load other classes, or stop the file before a class declared after it. Declare the classes of that file unconditionally, and move other code to a file that declares no class.` |
| the same when PHP cannot load that file in every order: a class declared before a class of the same file that it extends, implements or uses, two files that need each other, a constant inherited from both the parent class and an interface | `... part of that file is refused: The class PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeForwardChild needs PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeForwardMiddle, which is declared later in the same file, so PHP may not have declared ... yet when it reaches that point, and then throws a "not found" Error while it includes the file. Declare ... before it, or in a file of its own.` |
| a constant or property that a class gets both from a trait and from itself, another trait or its parent class | `PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeTraitConflict gets the constant X both from ... itself and from the trait ...: when PHP composes ... from its traits, it evaluates and compares the two definitions and stops with a fatal error if they differ, and when one comes from the parent class, PHP 8.3 keeps the parent's definition and PHP 8.5 the trait's. Declare X in one place.` |
| the same when that file declares a class that PHP rejects, or may reject, when it links it: a `use` of something that is not a trait, a method that two traits supply, a method that the parent and an interface, or two interfaces, supply to a class that does not declare it, an abstract trait method next to a method the class inherits or a built-in enum method, trait adaptations, an enum or readonly class using a trait it cannot use, an interface named twice, a built-in interface implemented in a way PHP forbids or that the extension does not check, a PHP 8.4 property hook, asymmetric visibility, final or abstract property | `... part of that file is refused: The class PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeCollision gets the method m() from both ...CeCollisionA and ...CeCollisionB, which PHP rejects with a fatal error when it declares .... Declare m() in ..., or use one of the two traits.` |
| `===` between two arrays that both hold `NAN` | `The initializer of PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeNan::B compares arrays that hold NAN with ===: PHP answers true when both are the same array in memory and compares the elements otherwise, which the extension does not model. Compare the elements instead, or keep NAN out of the arrays.` |
| a PHPDoc type that reads a constant or the values of an enum, such as `key-of<self::T>` or `int<0, Limits::MAX>`, when the extension cannot evaluate that constant or PHPStan computes another value from it | `The PHPDoc type in ... reads PhpstanContracts\Tests\Fixtures\PdcValues::NEG, which PHP evaluates to [-5 => 'a', -4 => 'b'] while PHPStan computes array{-5: 'a', 0: 'b'} from it. Write the type with the values PHP gives, as literals.` |
| a PHPDoc type that reads a constant of a class built into PHP or an extension, such as `int<0, \ReflectionMethod::IS_FINAL>` (its value comes from PHPStan's stubs, not from the PHP that runs the code) | `The PHPDoc type in ... reads ReflectionMethod::IS_FINAL, whose value the extension does not take from PHPStan, and it cannot evaluate it: Constant ReflectionMethod::IS_FINAL belongs to a class built into PHP or an extension, whose value the extension does not take from its stubs. Write its value as a literal.` |
| `from()` or `tryFrom()` on a pure enum that does not declare one | `Flag is not a backed enum, so it has no from().` |
| an enum without cases, as a type or with `from()` and `tryFrom()` | `Enum PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeNoCases has no cases, so no value of it exists, and the extension models an enum through its cases. Add a case to PhpstanContracts\Tests\Fixtures\ConstantEvaluation\CeNoCases, or keep it out of verified code.` |
| `Foo::class` | `Class name constants (::class) are not part of the verified subset.` |
| `$$name`, `$f()` | `Variable variables ($$name) are forbidden in verified methods.` and `Dynamic function calls are forbidden in verified methods.` |
| `$obj->$prop` | `Dynamic property access ($obj->$prop) is forbidden in verified methods.` |
| `array`, `array<mixed>`, `array<int\|string, V>`, `non-empty-array<int\|string, V>` as a type | `Type array<int\|string, int> is not supported in verified methods: declare the type of the keys, array<string, V> or array<int, V>.` |
| an input list whose union element takes an int as a float, `list<float\|string>` | `Type list<float\|string> is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in a list, so an element may hold an int. Use int (for example cents) or a list of data classes with a native float property.` |
| a list of lists, `list<list<int>>` | `Type list<list<int>> is not supported yet: a list of lists is not modelled. Use a list of data classes or of array shapes.` |
| an optional key, `array{net: int, vat?: int}` | `Type array{net: int, vat?: int} is not supported: the optional key vat may be missing, which is not modelled. Make the key required, with a nullable value if it can be absent.` |
| a list shape whose elements have different types, `array{int, string}` | `Type array{int, string} is not supported: the elements of a list shape must all have the same type, as in array{?string, ?string}. Use an array shape with string keys, such as array{surname: ?string, count: int}, or a data class.` |
| a list shape as an input, `@param array{int, int} $pair` | `Type array{int, int} is not supported as an input: PHPStan accepts for it an array with more keys, or with its keys in another order, such as after asort(), so it is not known to be a list. Declare list<T> with #[Requires('count($x) === 2')], or an array shape with string keys.` |
| the empty shape `array{}` | `Type array{} is not supported: declare list<T> for a list that may be empty.` |
| a list or a shape of floats as an input | `Type list<float> is not supported for an input: PHP does not convert the values of an array and PHPStan accepts an int for a float in a list, so an element may hold an int. Use int (for example cents) or a list of data classes with a native float property.` |
| an array literal with string keys that PHP converts to ints, such as `'1'` | `The key '1' is converted by PHP to the int key 1: write the int 1, or a key that is not a decimal number.` |
| an array literal with both int and string keys, `[1 => 'a', 'b' => 'c']` | `An array literal with both int and string keys is not supported: declare array<string, V> or array<int, V>, and use keys of one type.` |
| a literal mixing keys and no keys, `[1, 'a' => 2]` | `An array literal is either a list without keys, such as [1, 2], or a shape with string keys, such as ['net' => 1]; mixing the two is not supported.` |
| a duplicate key in a literal | `Key 'net' appears twice in this array literal; PHP keeps the last value. Write it once.` |
| elements of different types, `[1, 'a']`, `[1, 2.0]` | `The elements of this list have different types (int and string); a list must hold a single type. Convert the elements first, such as (float) $x, or use an array shape with a key per value.` |
| a nested list literal `[[1], [2]]` | `A list of lists is not supported yet: nested lists are not modelled. Use a list of data classes or of array shapes.` |
| `[...$shape]`, a spread of anything but a list | `Only a list<T> can be spread in a list literal, not `$shape` (array{net: int, vat: int}): PHP keeps the keys of other arrays, which are not 0..n-1. Spread a list, or build the array with its keys.` |
| `$list['a']`, `$list[$float]`, `$list[$nullable]` | `The index of a list must be an int, not a string: PHP converts some strings and floats to int keys, which is not modelled. Use an int index; for a float, check it and cast it with (int).` |
| `$shape[$k]` with a key that is not a literal | `The key of an array shape must be a string literal naming one of its keys, such as $totals['net'].` |
| `$shape['gross']` for a key the shape does not have | `array{net: int, vat: int} has no key 'gross'; its keys are 'net' and 'vat'.` |
| `$shape->net` | `An array shape is read with ['net'], not ->net.` |
| `$string[0]` | `Reading [...] is only supported on lists and array shapes, not on a string; string offsets are not supported, use str_starts_with() or strlen().` |
| `[][0]` | `This list is always empty, so reading from it always reads a missing key; append to the list before reading it, or check count() first.` |
| `$a == $b`, `!=`, `<>` with an array operand | `Arrays compared with == are compared loosely, with type juggling on every element ([1] == [true], ['1e1'] == ['10']); use === on lists and maps, or compare the elements.` |
| `$a === $b` on two shapes, or on lists of shapes | `Array shapes compared with === also compare the order of their keys and any extra keys, which the type array{...} does not fix; compare the elements instead, such as $a['net'] === $b['net'].` |
| `$a === $b` on lists of floats | `Lists of floats cannot be compared with ===: PHP first checks whether both are the same array in memory, so [NAN] === [NAN] is false while $a === $a is true for $a = [NAN]. Compare count() and the elements instead, such as count($a) === count($b) && $a[0] === $b[0].` |
| `$a === $b` on lists of data classes | `Lists of objects cannot be compared with ===: objects are compared by identity; compare the fields of the elements.` |
| `<`, `<=`, `>`, `>=` on arrays | `Arrays cannot be ordered with <: PHP compares them by count, then key by key, which is not modelled. Compare count($list) or the elements.` |
| `count()` of a shape, `count($list, COUNT_RECURSIVE)` | `count() of an array shape is not supported: the type array{...} does not rule out extra keys. count() is supported on lists.` and `count() takes exactly one argument here; COUNT_RECURSIVE is not supported. Write count($list).` |
| `empty($list)`, `if ($list)` | `empty() relies on truthiness; write count($list) === 0.` |
| `isset()` or `??` through a list element, such as `$lines[$i]['net'] ?? 0` | ``?? on `$lines[$i]['net']` reads through the list element `$lines[$i]`, which is not modelled: PHP treats a missing element in the middle of the chain as unset. Check `isset($lines[$i])` first, or read `$lines[$i]['net']` into a variable.`` |
| any other array function, such as `array_map()`, `array_product()`, `sort()`, `implode()`, `is_array()` | `Call to array_product() is not part of the verified subset: of the array functions, only count(), in_array() and array_sum() are supported. Visit the elements with foreach instead.` |
| `in_array()` without `strict: true` on a string or a nullable value | `in_array() without strict: true compares with ==, which juggles a string; pass true as the third argument.` |
| `in_array()` on anything but a list, a list literal or a constant holding one | `in_array() is only supported on a list<T>, or on a list literal such as [self::A, self::B] or a class constant holding one.` |
| `in_array()` on a shape, or on a list of objects or shapes | `in_array() is only supported on a list or a list literal, not on an array shape; compare the values, such as $x === $totals['net'] || $x === $totals['vat'].` and `in_array() on a list of objects compares them by identity with strict: true and property by property without it, which is not modelled; compare a field instead.` |
| `in_array()` with a needle of another type than the elements | `in_array() needs a needle of the element type of the list: got float for a list<int>. Convert the needle first, such as (float) $x.` |
| a nullable value used as a number, string or float | `Expected a number (int or float) but got ?int, which may be null here: check it first with `!== null`, `isset()` or `??`.` |

A supported function is the built-in one. As in PHP, an unqualified call such as `abs($x)` in a namespace that declares its own `abs()` calls that function, so it is rejected, in the body and in contracts alike. `\abs($x)` is always the built-in one, and so is an unqualified call when the namespace declares no function of that name. The same holds for the supported constants: an unqualified `PHP_INT_MAX` in a namespace that declares its own `PHP_INT_MAX` reads that constant and is rejected, while `\PHP_INT_MAX` is always the built-in one. The same holds for `PHP_EOL` and the other [constants that depend on the platform](#constants-that-depend-on-the-platform): `\PHP_EOL`, or `PHP_EOL` in a namespace that declares no constant of that name, reads the built-in constant, and `namespace\PHP_EOL` reads the one of the current namespace. A contract string sees no `use` statement, so there `namespace\true`, `namespace\strlen()` and the like name that namespace's constant or function, as in PHP, and are refused; in the global namespace they are the built-in ones. Constant names are case-sensitive, except `true`, `false` and `null`. The check sees the declarations that PHPStan knows: a file that it neither analyses nor scans, such as when one file is analysed alone, can declare a function or a constant of the namespace without the check seeing it, so the fully qualified form is the one that does not depend on the files analysed (see [what a green run does not guarantee](limits-and-roadmap.md#what-it-does-not-guarantee)).

`min()` and `max()` take exactly two `int` arguments. `match` needs at least one arm, and without a `default` arm it must be exhaustive (see below).

`in_array($x, [a, b, c], true)` is translated as `$x === a || $x === b || $x === c`, which is what PHP computes. Without `true`, PHP compares with `==`, so the needle must be an `int`, a `float`, a `bool` or an enum case, where `==` is exact: `1 == 1.0` is true, as in PHP, and enum cases compare by identity. A string or a nullable needle needs `strict: true`, because `"1e1" == "10"` and `null == 0` are true. The haystack is a list literal, whose elements can be any supported expression, or a class constant such as `self::VALIDATORS` whose value is a list of scalars or enum cases.

Instance methods of any class are fine as long as they never touch `$this`. In an enum or a readonly data class, `$this` is supported, see below. In a class without any instance property, `$this` is supported as the receiver of a call, see [Calls to other methods](#calls-to-other-methods). A method that reads `$this->state` on a class with state is rejected.

### Class constants, `self` and `$this`

These need no new reasoning from the solver, only name resolution, and they are what most enum and value-object code is written with.

**`self::` and `static::`** resolve to the class that declares the method, in the body and in contracts: `return self::Immediate;` in an enum, `self::tryFrom($code)`, `new self(...)` in a data class. `static::` is late bound, so it only means that class when no subclass can change it: always in an enum, and in a class declared `final`. A `@final` PHPDoc tag does not count, because it does not stop a subclass at runtime. `parent::` is rejected.

**A class constant** is inlined as a literal when the extension evaluates its initializer, as PHP does, to a single int, float, string, bool or enum case. The initializer may use literals, `true`, `false`, `null`, `PHP_INT_MAX`, `PHP_INT_MIN`, `PHP_INT_SIZE`, `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN`, `PHP_FLOAT_DIG`, `NAN`, `INF`, the `M_*` math constants (`M_PI`, `M_E`, `M_SQRT2`, ...), the [constants that depend on the platform](#constants-that-depend-on-the-platform), other class constants and enum cases of your own code (with `->value` and `->name`), arrays with keys and spreads, reads of keys, `??`, the ternary and `?:`, and the operators on these operands: arithmetic on ints and floats (`+` also on two arrays, `%` only on ints, `**` only between ints with an int result), bitwise operators and shifts on ints, `.` on ints, strings, bools and `null`, `==` and the orderings on scalars, `===` and `!==` on any value, and the logical operators. An operand of another type is rejected even where PHP accepts it without a warning, such as a bool in arithmetic, a string in a bitwise operator or a float in `.`; so is anything else, with the construct named, and so are constants of classes built into PHP or an extension, such as `\PDO::PARAM_INT`. That includes constants computed from other constants, such as `const SIZE = self::RANGE_END - self::OFFSET;`. The value comes from the constant's initializer, and a `float` constant written as an int literal holds the float, as in PHP:

```php
public const int OFFSET = 98_000_000;

public const int RANGE_END = 99_000_000;
```

```php
#[Ensures('implies($result !== null, $result >= 98000000 && $result < 99000000)')]
#[Ensures('implies($result !== null, $result >= self::OFFSET && $result < ErpCode::RANGE_END)')]
public static function tryFrom(int $webId): ?int
{
    return $webId >= 0 && $webId < self::RANGE_END - self::OFFSET
        ? self::OFFSET + $webId
        : null;
}
```

The off-by-one version is refuted at the last id:

```
ErpCode.php:36: Postcondition #[Ensures('implies($result !== null, $result < self::RANGE_END)')] can be violated.
Counterexample: $webId = 1000000 => $result = 99000000 (return at line 39).
```

**A constant array** whose values are ints, floats, strings, bools, `null` or enum cases is a lookup table. It is read as the array PHP builds: a list when its keys are 0, 1, 2, otherwise the keys in the order PHP keeps them, all strings or all ints. `self::FACTORS[$unit]` with a `$unit` that the contract or the type restricts to the keys is proven, with a key outside them it is refuted with `contracts.undefinedKey` and the missing key as counterexample, and `isset()`, `array_key_exists()`, `??`, `count()`, `in_array()` and `return self::FACTORS;` (with `@return array<string, float>`) work as on any array. Every check of a scalar constant below applies to the values and the keys of the table: a deprecated constant or case, a float turned into a string or implicitly into an int (a float key is one), a global constant that does either, a constant that is not accessible. A table of arrays is rejected. Keys are numbered and normalised as PHP does, including the automatic key after a negative key, `+` and `...` spreads; `null` as a key is rejected (PHP 8.5 deprecates it), and so is an automatic key after `PHP_INT_MAX`, where PHP throws. The same checks apply to a backed enum, because PHP evaluates every case and every constant of it, inherited ones included, when a case, a constant, `from()` or `tryFrom()` is first read: a read is refused when another case or constant of the same enum has a refused initializer, and the message names the enum and that case or constant. A constant with a native type whose value does not fit it (`const int X = 'str'`, an int is accepted by `float`), an initializer that PHP fails on (a missing key or a modulo by zero, also inside an array), a case value that is not of the backing type, and two cases with the same value are refused as well, because PHP throws there. A `float` constant that holds an int, such as `const float RATE = 1;`, holds the float 1.0, also where another initializer reads it: `['a' => self::RATE]` is `['a' => 1.0]`, and `self::RATE === 1` is false. `new` evaluates every constant and property default of the class, its parents, interfaces and traits, so `new` is rejected when one of them is. PHP compiles the whole file of a class when it loads it, runs its top-level code and declares its classes in order, so reading a class, `new` and a static call are rejected when a file they load can stop there (see the table above). A constant array can be copied into a variable and written to, as the array of a literal can: `$table = self::FACTORS; $table['oz'] = 28.0;`.

Some initializers are rejected because a run of the code can see another value or none: one that reads a `#[\Deprecated]` constant or enum case, which from PHP 8.4 on triggers a deprecation and runs the error handler (the attribute is checked whatever version of PHP runs PHPStan), and one that turns a float into a string, such as `'v' . (0.1 + 0.2)`, whose digits depend on the `precision` ini setting. An ordering between a float and a string, `<`, `<=`, `>`, `>=` or `<=>`, is rejected for the same reason: PHP 8 orders a float and a non-numeric string by printing the float, so `(0.1 + 0.2) < '0.3!'` is true at the default precision and false at `precision=-1`. `==` and `!=` between them are accepted, because a finite float prints as a numeric string, which never equals a non-numeric one, and `INF` and `NAN` print the same at every precision. A float converted to an int implicitly, such as the operand of `1.5 | 0` or the offset of `self::NAMES[1.5]`, is rejected too: from PHP 8.1 on, it runs the error handler unless the float holds an integer in the range of int. A global constant other than the built-in ones listed above is rejected: PHP defines it only when its file has run, and `define()` can compute its value at run time. The same holds for reading a `#[\Deprecated]` enum case in the body.

`self::X` and `ClassName::X` are statically bound, so they are always accepted. `static::X` is accepted when the class is final or the constant is declared `final`. Otherwise a subclass can override the constant, and the access is rejected:

```php
/** Rejected: `static::` is late bound and MAX_ITEMS can be overridden. */
#[Ensures('$result <= 50')]
public static function itemsLateBound(int $items): int
{
    return min($items, static::MAX_ITEMS);
}
```

```
CartLimits.php:22: static::MAX_ITEMS is late bound: a subclass of PhpstanContracts\Examples\CartLimits can override the constant.
Use self::MAX_ITEMS, or make the class or the constant final.
```

**`$this` in an enum** is one of the cases. An enum instance method is a function of an implicit parameter of the enum type, so `$this === self::InStock`, `match ($this)` with its exhaustiveness check, `$this->value` and `$this->name` all work. **`$this` in a readonly data class** is a record of its properties, read with `$this->onHand`, under the same conditions as a parameter of that class (see [Readonly data classes](types.md#readonly-data-classes)). In both cases `$this` is printed first in a counterexample, like a parameter. A call to another method on `$this`, such as `$this->isFinal()`, works too, see below. **`$this` in a class without any instance property** has no state to model, so it is accepted only as the receiver of such a call, see [Calls to other methods](#calls-to-other-methods).

### Calls to other methods

A method can call another method, declared in any file: a helper of the same class, `$this->level()` in an enum, a getter of a data class, or a method of a class in another file or in a Composer package. The call is translated by translating the body of the callee, with its parameters bound to the arguments and `$this` to the object the method is called on. The proof sees exactly what the callee computes, so the callee does not need a contract of its own, and its safety checks are made for the arguments of this call:

```php
#[Ensures('$result >= 1 && $result <= 4')]
public function hierarchyLevel(): int
{
    return match ($this) {
        self::Administrator => 1,
        self::Validator => 2,
        self::Prescriber => 3,
        self::Viewer => 4,
    };
}

#[Ensures('implies($this === self::Administrator, $result)')]
#[Ensures('implies($this === $other, $result)')]
#[Ensures('implies($other === self::Administrator, $result === ($this === self::Administrator))')]
public function canManage(Role $other): bool
{
    return $this->hierarchyLevel() <= $other->hierarchyLevel();
}
```

With `<` instead of `<=`, a role can no longer manage itself, and the counterexample says which one:

```
Role.php:41: Postcondition #[Ensures('implies($this === $other, $result)')] can be violated.
Counterexample: $this = Role::Validator, $other = Role::Validator => $result = false (return at line 44).
```

**The `#[Requires]` of the callee are checked at the call.** A call that can break one is reported as `contracts.requiresViolated`, with the values of the caller's inputs:

```
CallFixture.php:45: The call to PhpstanContracts\Tests\Fixtures\CallFixture::halve() can violate its precondition #[Requires('$x >= 0')].
Counterexample: $x = -1.
```

The same check in [`examples/RealWorld/DeliveryLabel.php`](../examples/RealWorld/DeliveryLabel.php): `plural()` requires `$days >= 2`, `shortDelay()` calls it only for more than one day and is proven, and `shortDelayBroken()` guards with `>= 1`:

```
DeliveryLabel.php:76: The call to PhpstanContracts\Examples\RealWorld\DeliveryLabel::plural() can violate its precondition #[Requires('$days >= 2')]. Counterexample: $days = 1.
```

**A service without state** is a `final` class with no instance property, such as `examples/RealWorld/ReconciliationDeltaGuard.php`: its methods call each other through `$this`, and there is nothing of `$this` to prove, so each call is translated with the body of its callee. Static properties and class constants do not count as state.
```php
#[Ensures('implies($ledgerCents === $bankCents, $result)')]
#[Ensures('implies($result, abs($ledgerCents - $bankCents) <= 100)')]
#[Ensures('implies(abs($ledgerCents - $bankCents) <= 100, $result)')]
public function isMatched(int $ledgerCents, int $bankCents): bool
{
    return $this->withinTolerance($this->deltaCents($ledgerCents, $bankCents));
}
```
`isMatchedBroken()` passes the signed difference instead, so a bank line far below the ledger line counts as matched:
```
ReconciliationDeltaGuard.php:39: Postcondition #[Ensures('implies($result, abs($ledgerCents - $bankCents) <= 100)')] can be violated.
Counterexample: $ledgerCents = 99999899, $bankCents = 100000000 => $result = true (return at line 42).
```
A class with any instance property is rejected, even a `private readonly` dependency: the proof would have to model it, and a promoted constructor service is not data. `$this` itself, compared or passed as an argument, is rejected too, with a reason that says to use it as the receiver of a call. In a class that is not final, the same rule as for any call applies: only a `final` or `private` method can be called through `$this`.
A safety check inside the callee is reported at the line of the call, and says which call it comes from: ``Possible integer overflow: `$x * 2` can leave the PHP int range, in the call to PhpstanContracts\Tests\Fixtures\CallFixture::double().`` When the callee calls another method, the message names the whole chain, from the call on the reported line to the method that holds the check: ``..., in the call to PhpstanContracts\Tests\Fixtures\CallFixture::quadruple(), through PhpstanContracts\Tests\Fixtures\CallFixture::double().``

What can be called:

| Call | Condition |
|---|---|
| `self::helper($x)`, `ClassName::helper($x)` | A static method. The call is bound at compile time. |
| `$this->level()`, `$other->level()`, `$cart->coupon->total()` | The object is an enum case or a data object. PHP picks the method from the runtime class, so the class must be `final` (an enum always is), or the method `final` or `private`. A `private` method is the one of the class whose code makes the call: from a class that declares a private `m()`, `$object->m()` runs that `m()` even when the object is a subclass with a public `m()` of its own, and so does the proof. |
| `$this->helper($x)`, `$this->helper($x)->other()` in a class without any instance property | `$this` has no state to model, so it is the receiver of the call and nothing else; the callee sees the same `$this`, so it can call `$this->other()` in turn, also when it is declared in a parent class of the same file. The dispatch rule is the one above: the class must be `final`, or the method `final` or `private`. A class with any instance property, of any visibility, inherited or from a trait included, is rejected, see below. |
| `static::helper($x)` | `static::` looks the method up in the called class, where a subclass's own `helper()` wins even over a private one. So the class must be `final`, or the method `final` and not `private`. |
| arguments | Positional or named. A missing argument takes its default value. An `int` is converted for a parameter whose native type is `float` or `?float`, as PHP does. PHP converts by the native type only, so a parameter without a native type, or whose native type does not match its PHPDoc type, is rejected. Any other mismatch of types is rejected. |

The callee must itself be in the verified subset; when it is not, the reason is given: ``The call to PhpstanContracts\Tests\Fixtures\CallFixture::loops() cannot be verified: Only foreach over a list is supported: ...``. Recursion, methods from a trait, methods marked `#[\Deprecated]` (calling one triggers `E_USER_DEPRECATED`, which runs the error handler), generators (``PhpstanContracts\Tests\Fixtures\Generators::five() contains a yield, so calling it returns a Generator.``) and calls inside a contract are rejected.

**Calls across files.** The callee can be declared in any PHP file on disk: another file of the project, a directory that PHPStan only scans, or a package under `vendor/`. [`LoyaltyTier.php`](../examples/RealWorld/LoyaltyTier.php) holds an enum whose `discountBasisPoints()` is capped at 20%, and [`LoyaltyPricing.php`](../examples/RealWorld/LoyaltyPricing.php) prices an order with it:

```php
/**
 * @param int<0, 1000000000> $cents
 */
#[Ensures('$result >= 0 && $result <= $cents')]
public static function priceAfterLoyalty(int $cents, LoyaltyTier $tier): int
{
    return intdiv($cents * (10000 - $tier->discountBasisPoints()), 10000);
}
```

It is proven for every tier. The bug below is in `LoyaltyTier.php`, where a typo gives Gold 105.00% instead of 15.00% (`discountBasisPointsBroken()`). The method that breaks is the one that relies on it, in the other file:

```
LoyaltyPricing.php:32: Postcondition #[Ensures('$result >= 0 && $result <= $cents')] can be violated.
Counterexample: $cents = 20, $tier = LoyaltyTier::Gold => $result = -1 (return at line 35).
```

`new` works the same way: [`RefundPolicy.php`](../examples/RealWorld/RefundPolicy.php) builds a `Refund` declared in [`Refund.php`](../examples/RealWorld/Refund.php), under the conditions of [data classes](types.md#readonly-data-classes). The constructor of that class must still do nothing but promote its properties: when it gains logic, the callers are rejected, with the message of the table below.

**Why it works across files.** The proof translates the body of the callee, so it assumes nothing about it: whether its file is analysed, annotated, proven, or silenced by a baseline does not change the result, and a counterexample is a real run of the code. PHPStan's result cache normally re-analyses a file when the signatures it uses change, not when a body in another file does, so the extension tells it which files each proof read: the bodies and constructors it translated, the constants, enums, parents, interfaces and traits it looked at, and the classes that did not exist. Editing any of them, even only the body of a method, in a project file, a scanned directory or a package in `vendor/`, makes PHPStan analyse the caller again. That needs PHPStan 2.3 or later. The price is that editing a file re-analyses the files whose proofs read it: the answers of Z3 for scripts that did not change come from the [proof cache](getting-started.md#cost).

**Limits.** A chain of more than 16 nested calls, or more than 256 translated bodies for one verified method (a method counts once per call that reaches it), is rejected with the chain of calls, so that a rule does not turn into a very large script:

```
CrossFileFixture.php:102: The call to PhpstanContracts\Tests\Fixtures\CrossFile\Chain::level1() cannot be verified: PhpstanContracts\Tests\Fixtures\CrossFile\CrossFileFixture::moreBodiesThanTheLimit() would translate more than 256 bodies of called methods, counting a method once per call that reaches it (this call is reached through PhpstanContracts\Tests\Fixtures\CrossFile\CrossFileFixture::moreBodiesThanTheLimit() -> PhpstanContracts\Tests\Fixtures\CrossFile\Chain::level1() -> PhpstanContracts\Tests\Fixtures\CrossFile\Chain::level2()). Split the rule into smaller verified methods, or call fewer helpers from it.
```

`Enum::cases()` and the other methods that PHP provides have no body to translate. They are rejected with what to write instead:

```
Rejected.php:202: PhpstanContracts\Examples\RealWorld\ShippingZone::cases() is built into PHP, so there is no body to translate; write the cases you need as a list, such as [ShippingZone::Domestic, ShippingZone::Europe, ...].
```

A class that is declared twice in its file, such as both branches of an `if (PHP_VERSION_ID < 80300)`, is rejected, because PHPStan reflects the first declaration and PHP runs the one the condition picks. Recursion is not supported, and the callee's own `#[Ensures]` are never assumed: that is [contract-based verification](limits-and-roadmap.md#roadmap), which is not done yet.

### Calls that throw

A called method can throw. The `throw` counts as a `throw` of the verified method, under the path that reaches it: the `#[Throws]` declarations of the caller must allow it, with the meaning of [Exceptions](#exceptions). [`ErpCode::from()`](../examples/RealWorld/ErpCode.php) is a guard that throws when the web id is outside the reserved range. [`ErpExport::exportLine()`](../examples/RealWorld/ErpExport.php) calls it and declares the same range, and is proven:

```php
#[Throws(\InvalidArgumentException::class, when: '$webId < 0 || $webId >= 1000000')]
#[Ensures('str_starts_with($result, "ERP-")')]
public static function exportLine(int $webId): string
{
    $code = ErpCode::from($webId);

    return 'ERP-' . $code;
}
```

`exportLineBroken()` declares `when: '$webId < 0'` and forgets the upper bound. The guard throws for ids that the declaration says are fine, and the report names the call:

```
ErpExport.php:35: `throw new \InvalidArgumentException('The web id is outside the range reserved for the web shop.')` can be reached where the #[Throws] declarations do not allow it: they allow it only where #[Throws(InvalidArgumentException::class, when: '$webId < 0')] holds, in the call to PhpstanContracts\Examples\RealWorld\ErpCode::from(). Counterexample: $webId = 1499292.
```

A caller that does not declare the exception is reported as "can be reached where no #[Throws] allows it", and a caller whose `#[Requires]` make the throw unreachable is proven without any `#[Throws]`. The call must be the whole value of a `return` or of an assignment, or a whole branch of a `match`, `?:` or `??` in such a position. Anywhere else the exception would leave the method from the inside of an expression, and the call is rejected with the rewrite to make:

```
CrossFileFixture.php:188: The call to PhpstanContracts\Tests\Fixtures\CrossFile\WebId::from() can throw, which is only supported where the call is the whole value of a return or an assignment: assign its result to a variable first, such as $value = WebId::from($id);
```

## Loops

A `foreach` over a `list<T>` is supported, by value, with or without the key. A rule such as "the parts of a split add up to the total" or "the total of the lines is never negative" can then be proven over the lines of an order:

```php
/**
 * @param list<OrderLine> $lines
 */
#[Requires('count($lines) <= 20')]
#[Ensures('$result >= 0')]
#[Ensures('implies(count($lines) === 0, $result === 0)')]
public static function total(array $lines): int
{
    $total = 0;
    foreach ($lines as $line) {
        $total += $line->quantity * $line->unitCents;
    }

    return $total;
}
```

This is proven for every order of up to 20 lines, quantities in `1..1000` and unit prices in `0..1000000`, and it includes the check that `$total += ...` never overflows, in every iteration. The whole file is [`examples/RealWorld/OrderTotals.php`](../examples/RealWorld/OrderTotals.php).

What a loop body can hold:

| In the body | Notes |
|---|---|
| assignments and compound assignments to local variables | An accumulator keeps its type: `$total = 0; ... $total += 0.5;` is rejected with `Variable $total changes type from int to float.` |
| `if`, `elseif`, `else`, `match` | As anywhere else. |
| `break`, `continue`, `break 2`, `continue 2` | The level must be an integer literal that does not exceed the number of loops around the statement. `continue 2` leaves the inner loops and ends the iteration of the outer one. |
| `return` | The first element that matches, for example. The report says which `return` was taken, as usual. |
| `throw` and `#[Throws]` | With the same "if and only if" meaning as outside a loop, see [Exceptions](#exceptions): the condition of a `throw` in the third iteration includes the two iterations before it. |
| `$out[] = $x`, `$out = [...$out, $x]` | On a list built in the method, which is how a result list is built: `$parts = []; foreach (...) { $parts[] = ...; }`. |
| another `foreach`, within the budget | See [The budget](#the-budget). |
| a call to another method, in any file | Its own loops are unrolled in place, with the bound of its own `#[Requires]`. A `contracts.loopBound` of such a loop is reported at the call. |

After the loop, the key and the value hold the last values they had, as in PHP. A variable that is first assigned in the body is not defined after the loop, because the list can be empty: reading it is rejected with `Variable $seen is not defined at this point.`

PHP iterates the array as it was when the loop started. The extension does the same: appending to a list that the loop iterates, which is allowed on a list built in the method, does not add iterations, and `$work = []` in the body does not stop the loop. Appending to a parameter is rejected as everywhere (`Appending to $amounts, a list received from outside the method, is not supported: ...`).

### How a loop is proven

The body is translated once per iteration, up to a bound `N`, and each iteration only runs if the list has an element for it. That is exact for every list of at most `N` elements. For a longer list, the unrolled code does not describe what PHP runs, so the extension adds one more obligation, `contracts.loopBound`: the list never has more than `N` elements. **The bound is never assumed.** A proof is only reported as complete when the obligation holds too, and when it does not, the method fails with the list that breaks it.

A `foreach` always ends, since a list is finite, so no termination argument is needed.

### Lists of any length

A loop over a list that no `#[Requires]` bounds is first tried another way, which covers every length and needs no annotation. The body is translated once, as one arbitrary iteration: a position somewhere in the list, and variables of which only the type is known. What holds there holds in every iteration, so when every check of the method passes, the method is proven for lists of any length and nothing is reported. This finds the position of an amount in a list of any length:

```php
#[Ensures('$result >= -1 && $result < count($amounts)')]
#[Ensures('implies(count($amounts) === 0, $result === -1)')]
#[Ensures('implies($result >= 0, $amounts[$result] === $wanted)')]
public static function positionOf(array $amounts, int $wanted): int
{
    foreach ($amounts as $i => $amount) {
        if ($amount === $wanted) {
            return $i;
        }
    }

    return -1;
}
```

It suits a loop whose result does not depend on what the iterations before it computed: the first element that matches, the first refusal of a rule applied to each line, an exception for a bad line, a check that nothing in the body can overflow.

It does not prove a contract that needs to know what the earlier iterations left in a variable. In `$total += $line->quantity * $line->unitCents`, the iteration starts from any `$total` of type `int`, a negative one or `PHP_INT_MAX` included, so neither `$result >= 0` nor the absence of overflow follows. The same goes for the elements and the length of a list that the loop builds, and for `all()`, `count_if()` and `array_sum()` over a list without a bound. The loop is then unrolled as described above, with the bound below, and the message of `contracts.loopBound` says which variables the attempt knew nothing about. A counterexample always comes from the unrolling, so it is always a real run.

### The bound

`N` is chosen, in this order, from:

1. a conjunct of a `#[Requires]` of the form `count($lines) <= 20`, `count($lines) < 21`, `20 >= count($lines)`, `21 > count($lines)` or `count($lines) === 20`, joined by `&&` or `and` at the top level of the contract, with an integer literal or an integer class constant for the number. The loop over `$lines` uses the smallest bound given to `$lines`;
2. otherwise the largest bound given to any list of the method, which covers a loop over a list built from a bounded one;
3. otherwise the number of elements of a list literal;
4. otherwise `contracts.loopUnroll`, `10` by default.

With a bound from a `#[Requires]`, the obligation is trivial: the precondition says the same thing. Without one, and when the [proof for any length](#lists-of-any-length) fails, the proof stops at ten elements and says so. Here is `OrderTotals::totalBroken()`, which has the same body as `total()` and no `#[Requires]`:

```php
#[Ensures('$result >= 0')]
public static function totalBroken(array $lines): int
```

```
OrderTotals.php:42: The proof unrolls this foreach up to 10 iterations, and $lines can have more. This is a limit of the proof, not a bug in the code.
If the real maximum is known, add #[Requires('count($lines) <= 50')]; otherwise raise contracts.loopUnroll.
The proof for a list of any length failed. It takes one iteration on its own, and knows only the type of $total when it starts.
Counterexample: $lines = a list of 11 elements starting with [OrderLine(quantity: 1000, unitCents: 999997), ...].
```

This diagnostic is a limit of the proof and not a bug in the code: PHP runs the method fine on that list, and the extension only tells you that the proof does not cover it. There are two ways out:

- **State the maximum** with `#[Requires('count($lines) <= 50')]`. A precondition is an assumption of the proof, so the callers have to respect it, as for any `#[Requires]`. This is the answer when the real maximum is known, such as the number of lines an order can have.
- **Raise `contracts.loopUnroll`** when the lists are short but the bound is not written down. It costs time, see [The cost](#the-cost).

When the loop is over a list that is not a parameter, a contract cannot name it, and the message suggests to bound the list it is built from with `#[Requires]`.

Because the bound is checked and not assumed, a wrong bound can never turn into a wrong proof: the worst a missing `#[Requires]` does is a `contracts.loopBound` report.

### The budget

A loop nest is unrolled as many times as the product of the bounds along the nesting: two loops over 20 lines each are 400 iterations of the inner body. When a nest would be unrolled more than `contracts.maxLoopUnroll` times (100 by default), the method is rejected before anything is sent to Z3:

```
These nested loops would be unrolled 20 × 20 = 400 times, more than contracts.maxLoopUnroll (100). Bound the lists more tightly with #[Requires], extract the inner loop into a smaller method of this file, or raise contracts.maxLoopUnroll.
```

Extracting the inner loop into a smaller method, with its own `#[Requires]`, keeps each unrolling small. Both parameters are described in [Getting started](getting-started.md#configuration).

### The cost

Unrolling multiplies the size of the problem by `N`, so a loop whose body is linear is nearly free and a loop whose body multiplies two variables is not. Measured with Z3 5.4.1 on the machine used for this documentation, for the whole method (every check of it), before `contracts.methodBudgetMs` existed, so with no limit per method. With the default budget of 60 s, a method that takes longer stops at 60 s and reports the checks it did not reach as `contracts.unknown`:

| Method | 10 elements | 20 | 50 | 100 |
|---|---|---|---|---|
| a sum of `list<int<0, 1000000>>` | 62 ms | 102 ms | 139 ms | 330 ms |
| a search with `break` and `continue` | 61 ms | 115 ms | 148 ms | 365 ms |
| a filter that builds a list | 123 ms | 394 ms | 2.7 s | 8.1 s |
| the total of an order, `$line->quantity * $line->unitCents` per line | 112 ms | 3.7 s | 34 s | 90 s |
| a discount split evenly, `array_sum($result) === $discountCents` | 405 ms | 821 ms | 3.9 s | 30 s, one check undecided |
| a discount split by weight, with a division by the sum of the weights | 30 s | 95 s, three checks undecided | | |

A loop over a hundred elements is fine when the body is linear. The cost is driven by non-linear arithmetic in the body times `N`: a product per line is comfortable up to 20 lines. The proportional split, where each line takes `intdiv($totalDiscount * $lineTotal, $subtotal)`, depends on where the remainder goes. When the last line takes it (`$discountCents - $allocated`), the sum is exact by construction, and Z3 proves it up to 5 lines (4.1 s at 5 lines). When the remainder is given back line by line in a second pass, as in the next section, the sum is proven up to 5 lines too, and answers `contracts.unknown` above that. Two nested loops of 5 elements take half a second, of 10 elements 26 seconds. A check that Z3 cannot settle within `timeoutMs` is reported as `contracts.unknown`, never as a pass.
### A discount split in proportion to the amounts
Each line takes the rounded-down share of its own amount, which leaves a few cents over, and a second pass gives them back one at a time to the lines that can still take one. The parts must add up to the discount, and the first part must stay within its own line. This is [`examples/RealWorld/ProportionalSplit.php`](../examples/RealWorld/ProportionalSplit.php):
```php
#[Requires('count($lineTotals) <= 3')]
#[Requires('$totalDiscount <= array_sum($lineTotals)')]
#[Requires('array_sum($lineTotals) >= 1')]
#[Ensures('count($result) === count($lineTotals)')]
#[Ensures('array_sum($result) === $totalDiscount')]
#[Ensures('$result[0] <= $lineTotals[0]')]
#[Ensures('$result[0] >= 0')]
public static function proportional(int $totalDiscount, array $lineTotals): array
{
    $subtotal = array_sum($lineTotals);
    $parts = [];
    $distributed = 0;
    foreach ($lineTotals as $lineTotal) {
        $part = intdiv($totalDiscount * $lineTotal, $subtotal);
        $parts[] = $part;
        $distributed += $part;
    }
    $residual = $totalDiscount - $distributed;
    $out = [];
    foreach ($parts as $i => $part) {
        if ($residual > 0 && $part < $lineTotals[$i]) {
            $part += 1;
            $residual -= 1;
        }
        $out[] = $part;
    }
    return $out;
}
```
`proportionalBroken()` leaves the second pass out, so the cents left by the rounding are lost:
```
ProportionalSplit.php:61: Postcondition #[Ensures('array_sum($result) === $totalDiscount')] can be violated.
Counterexample: $totalDiscount = 2, $lineTotals = [2, 3] => $result = [0, 1] (return at line 69).
```
The sum is the hard check. It needs the fact that the cents left over are fewer than the lines, so that one pass is enough, and that is a counting argument over every line at once, over products and divisions that Z3 cannot simplify. The time Z3 needs for it grows exponentially with the number of lines. When Z3 leaves a check `unknown`, the proof is asked again, first on its own and then cut by the length of the list, one question per length, the lengths from 10 sharing one question when the bound is above 10 (see [How it works](how-it-works.md#loops)). That is what decides the sum from 4 to 5 lines, where the main script alone gave up. Measured on the reference machine (24 cores, Windows, Z3 5.4.1, PHP 8.5) with `contracts.timeoutMs` set to 10000, as the duration of one `phpstan analyse` of a file that holds both methods, startup included, and with other programs running on the machine. Before is the repository at commit 661c243, after is this version:
| Lines | Before: `proportional()` | Before: `proportionalBroken()` | Before: run | After: `proportional()` | After: `proportionalBroken()` | After: run |
|---|---|---|---|---|---|---|
| 3 | proven | refuted | 6.4 s | proven | refuted | 6.4 s |
| 4 | sum `unknown` | `unknown` | 38.5 s | proven | refuted | 38.9 s |
| 5 | sum `unknown` | refuted | 43.8 s | proven | refuted | 44.6 s |
| 6 | not measured | not measured | not measured | sum `unknown` | refuted | 60.1 s |
| 8 | sum and an overflow check `unknown` | `unknown` | 95.2 s | sum `unknown` | refuted | 118.7 s |
The bound of the example is 3, not 5, only to keep the run of the bundled examples short: at 4 lines it took 3 min 4 s instead of 1 min 27 s. At 3 lines the sum was already proven, so nothing changes there. At 8 lines the sum stays out of reach. The message names what to change, here for the example with its bound raised to 8, and the same 10000 ms:
```
ProportionalSplit.php:25: Not proven: Z3 answered "unknown" within its limit of 10000 ms for #[Ensures('array_sum($result) === $totalDiscount')]. The proof unrolls the foreach at line 33 up to 8 iterations and the foreach at line 40 up to 8 iterations, and the code has a product of two variables (`$totalDiscount * $lineTotal`) and a division by a variable (`intdiv($totalDiscount * $lineTotal, $subtotal)`). The split of the proof by the length of $lineTotals did not decide the lengths 5, 6, 7, and 8. Try a smaller bound with #[Requires('count($lineTotals) <= 3')], a longer contracts.timeoutMs, or a #[Requires] that narrows the ranges.
```
The refuted method is still refuted at 8 lines, because one counterexample is enough and the cases that find it end the run. It is refuted at 12 and 20 lines too, with the default settings: a split has at most 12 cases, so the lengths from 10 to the bound share one, and the cases of the short lengths find the counterexample in 0.1 s. At 20 lines:
```
ProportionalSplit.php:61: Postcondition #[Ensures('array_sum($result) === $totalDiscount')] can be violated.
Counterexample: $totalDiscount = 1, $lineTotals = [1, 1] => $result = [0, 0] (return at line 69).
```

### Reading a diagnostic from a loop

Every iteration has its own copy of each safety check of the body, but the copies are reported once, at the line of the code, with the first iteration that fails:

```
ForeachFixture.php:394: Possible integer overflow: `$total + $amount` can leave the PHP int range, in iteration 2 (key 1) of the foreach at line 393.
Counterexample: $amounts = [9223372036854769954, 5854, -9223372036854775808, 0, 0, 0, 0, 0, 21656].
```

For nested loops, the message names the iteration of each: `in iteration 2 (key 1) of the foreach at line 341, in iteration 1 (key 0) of the foreach at line 340`. Lists are printed as PHP literals, a list of more than ten elements is shortened when a shorter one is also a counterexample, and every counterexample of a loop is replayed in PHP by the test suite, except `contracts.loopBound`, whose input the PHP method handles correctly (see [Testing](testing.md#counterexamples-are-replayed)).

Here the discount split of [`examples/RealWorld/DiscountSplit.php`](../examples/RealWorld/DiscountSplit.php) is proven: the cents that do not divide evenly go to the first lines, and the parts add up to the discount, to the cent, for any discount from 0 to 10,000,000 cents and any list of 1 to 20 lines:

```php
#[Requires('count($lineCents) <= 20')]
#[Ensures('count($result) === count($lineCents)')]
#[Ensures('array_sum($result) === $discountCents')]
public static function evenly(int $discountCents, array $lineCents): array
{
    $share = intdiv($discountCents, count($lineCents));
    $remainder = $discountCents - $share * count($lineCents);
    $parts = [];
    foreach ($lineCents as $i => $cents) {
        $parts[] = $i < $remainder ? $share + 1 : $share;
    }

    return $parts;
}
```

Forgetting the remainder is refuted, with the smallest case that shows it:

```
DiscountSplit.php:48: Postcondition #[Ensures('array_sum($result) === $discountCents')] can be violated.
Counterexample: $discountCents = 4, $lineCents = [5, 4, 8] => $result = [1, 1, 1] (return at line 57).
```

The solver may print another valid counterexample, with other values, on another platform or Z3 version: the contract and the line stay the same, and the replay in PHP checks whichever one it prints.

A loop that stops early works the same way. This one returns the position of the first line above a limit, skipping the lines that are free:

```php
#[Requires('count($lines) <= 20')]
#[Ensures('$result >= -1')]
#[Ensures('$result < count($lines)')]
#[Ensures('implies(count($lines) === 0, $result === -1)')]
public static function firstLineAbove(array $lines, int $limitCents): int
{
    foreach ($lines as $i => $line) {
        if ($line->unitCents === 0) {
            continue;
        }
        if ($line->quantity * $line->unitCents > $limitCents) {
            return $i;
        }
    }

    return -1;
}
```

### `array_sum()`

`array_sum($list)` is supported on a `list<int>` (a range of ints and `non-empty-list` included), in the body and in contracts. Any other list is rejected, with the reason: a list of floats returns the int `0` when it is empty and a float otherwise, and PHP converts `null`, booleans and numeric strings to numbers.

In the body, PHP adds the elements from left to right and switches to a float as soon as a partial sum leaves the `int` range, even when a later element brings it back. The extension checks every partial sum:

```
ArraySumFixture.php:53: Possible integer overflow: `array_sum($amounts)` can leave the PHP int range. Counterexample: $amounts = [1, 9223372036854775807].
```

In a contract, `array_sum()` is the mathematical sum, as `+` is. For an input list whose elements have both a lower and an upper bound, the proof also knows that the sum of the first `n` elements is between `n` times the lower bound and `n` times the upper one, which Z3 cannot derive on its own for a list of any length.

### Why not `while`, `for` and `do`

A `foreach` over a list ends, since the list is finite. A `while`, a `for` or a `do` needs an argument that it ends, a quantity that decreases at every iteration, and the extension has no way to state or check one yet. They are rejected with a message that points to `foreach ($list as $i => $item)` and to `count($list)` with `$list[$i]`. Loops without a bound, with an invariant written by the author, are on the [roadmap](limits-and-roadmap.md#roadmap).
## Exceptions

A guard that throws is the usual way to protect a method from an input it cannot handle. Moving the guard into a `#[Requires]` would change the method: it would no longer defend itself. `#[Throws]` keeps the guard and states when it fires:

```php
#[Throws(\InvalidArgumentException::class, when: '$webId < 0 || $webId >= self::SIZE')]
#[Ensures('$result >= self::OFFSET && $result < self::OFFSET + self::SIZE')]
#[Ensures('$result === self::OFFSET + $webId')]
public static function fromWebId(int $webId): int
{
    if ($webId < 0 || $webId >= self::SIZE) {
        throw new \InvalidArgumentException('The web id is outside the reserved range.');
    }

    return self::OFFSET + $webId;
}
```

The declaration means **"throws `E` if and only if the condition holds on entry"**, and both directions are proven:

- a `throw new T(...)` is reachable only where the condition of every `#[Throws]` that covers `T` (its class, a parent class or an interface) holds, and where the condition of every `#[Throws]` that does not cover `T` is false, since there that other exception must be thrown. A `throw` that no `#[Throws]` covers must be unreachable. Otherwise it is reported as `contracts.unexpectedThrow`, with an input that reaches it;
- when the condition holds, the method does not return. Otherwise it is reported as `contracts.throwsViolated`, with an input and the value returned.

So several declarations keep their meaning side by side. With `#[Throws(\LogicException::class)]` and `#[Throws(\InvalidArgumentException::class, when: '$x < 0')]`, an `InvalidArgumentException` is thrown exactly when `$x < 0`, and another `LogicException`, such as a `DomainException`, only when `$x >= 0`.

The report of `contracts.unexpectedThrow` spells out where the declarations allow the `throw`. Below, a `RangeException` thrown for every `$x < 10` breaks the other declaration, since an `InvalidArgumentException` must be thrown when `$x < 0`:

```
ThrowsFixture.php:252: `throw new \RangeException('Small.')` can be reached where the #[Throws] declarations do not allow it:
they allow it only where #[Throws(RangeException::class, when: '$x < 10')] holds and #[Throws(InvalidArgumentException::class, when: '$x < 0')] does not hold.
Counterexample: $x = -1.
```

A `throw` of a class that no `#[Throws]` covers is reported as "can be reached where no #[Throws] allows it".

The `#[Ensures]` are proven for the paths that return, which is what they describe. The guard with `>` instead of `>=` lets the first id past the range through, and both checks say so:

```
ThrowsFixture.php:34: #[Throws(InvalidArgumentException::class, when: '$webId < 0 || $webId >= self::SIZE')] is violated:
the method can return although the condition holds. Counterexample: $webId = 1000000 => $result = 99000000 (return at line 42).
ThrowsFixture.php:35: Postcondition #[Ensures('$result < self::OFFSET + self::SIZE')] can be violated.
Counterexample: $webId = 1000000 => $result = 99000000 (return at line 42).
```

**A `throw` that no `#[Throws]` declares must be unreachable.** This is how a consistency check, such as a `default` arm of a `match` that cannot happen, is proven dead. `ErpCode::shard()` in [`examples/RealWorld/ErpCode.php`](../examples/RealWorld/ErpCode.php) is proven:

```php
#[Requires('$webId >= 0 && $webId < 1000')]
#[Ensures('$result >= 1 && $result <= 2')]
#[Ensures('implies($webId < 500, $result === 1)')]
public static function shard(int $webId): int
{
    return match (intdiv($webId, 500)) {
        0 => 1,
        1 => 2,
        default => throw new \LogicException('Unknown shard.'),
    };
}
```

`shardBroken()` has the same body with a domain that grew to 1500 ids, so the `default` arm can be reached:

```
ErpCode.php:98: `throw new \LogicException('Unknown shard.')` can be reached where no #[Throws] allows it. Counterexample: $webId = 1000.
```

Without `when`, `#[Throws(E::class)]` allows `E` on any path where no other declaration forbids it, and proves nothing about when it happens: only the paths that return are checked.

What a `throw` can be:

| Form | Condition |
|---|---|
| `throw new E('message', 3);` | A statement. `E` is a concrete `Throwable` whose constructor is the one of `Exception` or `Error`, which only stores its arguments: the built-in exceptions and the classes that extend them without a constructor of their own. The message must be a string, the code an int, the previous exception `null`. The arguments are translated like any expression. |
| `throw E::factory($a, $b);` | A statement, with the rules below. |
| `$value ?? throw new E()`, `$ok ? $x : throw new E()`, `default => throw new E()` | A whole branch of `??`, `?:` or `match`, whose value is returned or assigned to a variable. The path that throws stops there, so nothing is computed with the missing value. |

**A static factory can build the exception.** Domain exceptions are often built by named factories, so `throw E::factory(...)` is accepted too, and `self::factory(...)` and `static::factory(...)` inside the exception class itself. `examples/RealWorld/CustomerCode.php` guards the same reserved range as `ErpCode`:

```php
#[Requires('$webId > -1000000000 && $webId < 1000000000')]
#[Throws(CodeRangeException::class, when: '$webId < 0 || $webId >= self::RANGE_END - self::OFFSET')]
#[Ensures('$result >= self::OFFSET && $result < self::RANGE_END')]
public static function from(int $webId): int
{
    $code = self::OFFSET + $webId;
    if ($code < self::OFFSET || $code >= self::RANGE_END) {
        throw CodeRangeException::outOfReservedRange($webId, $code, self::OFFSET, self::RANGE_END);
    }

    return $code;
}
```

`from()` is proven. `fromBroken()` lets the first code after the range through:

```
CustomerCode.php:42: #[Throws(CodeRangeException::class, when: '$webId < 0 || $webId >= self::RANGE_END - self::OFFSET')] is violated:
the method can return although the condition holds. Counterexample: $webId = 1000000 => $result = 99000000 (return at line 50).
```

The rules for a factory:

- It is a `static` method that the throwing method can access, and its **native** return type is one exception class: the class itself, `self` or `static`. `static` stands for the class that the call names. A PHPDoc `@return` is not enough, since PHP does not enforce it. An interface, a union, a nullable type, `never`, `stdClass` or no return type is rejected.
- The class that is matched against `#[Throws]` is that return type. A `#[Throws]` on the class or on one of its parents allows the throw. A `#[Throws]` on a subclass only does not, since the object may be of the declared class and not of the subclass.
- If the return class is not `final`, the object may also be an instance of a subclass, so a `#[Throws]` with a `when` condition on a subclass of it (or on an interface) is rejected: the proof cannot tell which condition the object falls under. Make the return class `final`, or declare a final subclass as the return type.
- The arguments are translated like any expression, so an overflow or a division by zero in an argument is reported, and they are checked against the parameters like the arguments of a [call to another method](#calls-to-other-methods): an `int` converts to a parameter whose native type is `float`, and nothing else is converted. A parameter without a default value needs an argument. Named arguments work, and a variadic or by-reference parameter is rejected.
- A factory that carries `#[Requires]`, `#[Throws]` or `#[\Deprecated]` is rejected: its precondition would not be checked, and the proof assumes that it returns normally.
- **The body of the factory is never read**, and it may be in another file. The proof assumes that the factory returns an instance of its declared class without throwing anything itself, see [What it does not guarantee](limits-and-roadmap.md#what-it-does-not-guarantee).
A `throw` inside an operation, such as `($n ?? throw new E()) + 1`, or in a condition, is rejected: the rest of the expression would be computed on a path that has already ended. `try`/`catch` is still rejected, so an exception always leaves the method.

## Constants that depend on the platform

`PHP_EOL`, `DIRECTORY_SEPARATOR`, `PATH_SEPARATOR`, `PHP_OS_FAMILY` and `PHP_SHLIB_SUFFIX` exist to write code that runs on every system, and verified code can read them. Their value is not the same everywhere, so the extension proves a contract once for each system, with that system's value, and reports the systems where it fails. By default it proves for Linux, macOS and Windows, and [`contracts.platforms`](getting-started.md#configuration) selects the systems of your project. These constants can be read in a method body, in a contract, in a constant initializer and in a PHPDoc type.

| Constant | Linux | macOS | Windows |
|---|---|---|---|
| `PHP_EOL` | `"\n"` | `"\n"` | `"\r\n"` |
| `DIRECTORY_SEPARATOR` | `'/'` | `'/'` | `'\'` |
| `PATH_SEPARATOR` | `':'` | `':'` | `';'` |
| `PHP_OS_FAMILY` | `'Linux'` | `'Darwin'` | `'Windows'` |
| `PHP_SHLIB_SUFFIX` | `'so'` | `'so'` | `'dll'` |

A method that gets the same proof on every system is proven once, and its messages name no system. Every method that reads none of these constants is in that case. Linux and macOS differ only for `PHP_OS_FAMILY`, so most methods share one proof for the two, and a failure on both is reported once, as `Counterexample on Linux and macOS`.

### A contract that holds on some systems only

Appending `PHP_EOL` adds one byte on Linux and macOS and two on Windows:

```php
#[Ensures('strlen($result) === strlen($line) + 1')]
public static function appendsOneByte(string $line): string
{
    return $line . PHP_EOL;
}
```
```
LineBreaks.php:18: Postcondition #[Ensures('strlen($result) === strlen($line) + 1')] can be violated. Counterexample on Windows: $line = '' => $result = "\x0D\x0A" (return at line 21). It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false.
```

The counterexample is a real run on the system it names: `"\x0D\x0A"` is the Windows line break, so the values do not reproduce on Linux. `It is proven on` lists the systems where the contract holds, and the last sentence is the line to write if the code never runs on the failing ones (see [below](#choosing-the-systems)). When the contract fails on every system, each group of systems that share a proof gets its own sentence, and there is no advice, since there is no system left to turn off:

```php
#[Ensures('strlen($result) === 1')]
public static function endsAWord(): string
{
    return 'ab' . PHP_EOL;
}
```
```
LineBreaks.php:24: Postcondition #[Ensures('strlen($result) === 1')] can be violated. Counterexample on Linux and macOS: no parameters => $result = "ab\x0A" (return at line 27). Counterexample on Windows: no parameters => $result = "ab\x0D\x0A" (return at line 27).
```

The other checks name the systems the same way: `Possible integer overflow: ... Counterexample on macOS: ...`. A check that Z3 could not settle for one system says `Not proven on macOS: ...`. A method that reads `PHP_OS_FAMILY` is refuted on the systems whose value breaks the contract, one at a time, because their values differ.

A runnable example is in [`examples/RealWorld/ExportFile.php`](../examples/RealWorld/ExportFile.php). `line()` ends a row of a text export with `PHP_EOL` and `path()` joins a directory and a file name with `DIRECTORY_SEPARATOR`: both are proven on every system. `lineBroken()` ends the row with a literal line feed, which is the line ending of Linux and macOS only:

```php
#[Ensures('str_ends_with($result, PHP_EOL)')]
public static function lineBroken(string $row): string
{
    return $row . "\n";
}
```
```
ExportFile.php:24: Postcondition #[Ensures('str_ends_with($result, PHP_EOL)')] can be violated. Counterexample on Windows: $row = '' => $result = "\x0A" (return at line 27). It is proven on Linux and macOS. If the code never runs on Windows, set contracts.platforms.windows to false.
```

### Choosing the systems

The systems of the proofs are a setting of the whole project, in `phpstan.neon`:

```neon
parameters:
	contracts:
		platforms:
			macos: false
```

Each system is a key, set to `true` (the default) or `false`. A system set to `false` is left out: no proof runs for it, no error can be reported for it, and a green run says nothing about it. Every proof is still a real proof, over the systems that remain. Turn a system off only when the code never runs on it in production. A service that is deployed in Linux containers can set `macos: false` and `windows: false`: a container on a Mac runs Linux, so Linux is the system that counts. The systems that are not modelled are listed in [Limits and roadmap](limits-and-roadmap.md#what-it-does-not-guarantee).

Turning macOS off changes no proof for a method that reads only `PHP_EOL`, `DIRECTORY_SEPARATOR`, `PATH_SEPARATOR` or `PHP_SHLIB_SUFFIX`, because macOS and Linux give them the same value. It matters for `PHP_OS_FAMILY`. Changing the setting analyses the whole project again once. `vendor/bin/phpstan dump-parameters` shows the systems in effect, and the [timing report](getting-started.md#configuration) writes the systems of each proof on its line. When all three systems are turned off, every method that has a contract is reported as `contracts.unsupported`: `contracts.platforms sets linux, macos and windows to false, so there is no system to prove this method on. Set to true the systems the code runs on.`

### Can I ignore a failure on one system?

Not with `phpstan-ignore`, which names a check and not a system. `// @phpstan-ignore contracts.ensuresViolated` hides that check for every system, and it keeps hiding it if a later change makes the contract fail on Linux too. It also has to be written on the line of the attribute, where the error is reported: on the line of the `return` it hides nothing, and PHPStan reports that the ignore matched nothing.

An `ignoreErrors` entry can match the message of a macOS-only failure, because the message names its systems. The pattern has to match the whole message, so that it stops matching when the failure reaches another system. PHPStan then reports the error and the unused entry:

```neon
parameters:
	ignoreErrors:
		-
			identifier: contracts.ensuresViolated
			message: '#^Postcondition .+ can be violated\. Counterexample on macOS: .+ It is proven on Linux and Windows\. If the code never runs on macOS, set contracts\.platforms\.macos to false\.$#'
```

A loose pattern such as `#Counterexample on .*macOS#` keeps matching when Linux starts failing too, and hides that failure as well. In both cases the proof is not narrower: the extension still proves the contract for macOS, and the entry hides one message. To say that the code never runs on a system, so that the proofs use it, there are two ways.

For the whole project, turn the system off with `contracts.platforms`, as above.

For one method in a project that does run on several systems, say it in a precondition. The method is then proven for the systems that remain, and no call can reach it on the others:

```php
#[Requires('PHP_OS_FAMILY !== "Darwin"')]
#[Ensures('$result === true')]
public static function neverCalledOnMacos(): bool
{
    return PHP_OS_FAMILY !== 'Darwin';
}
```

Every verified method that calls it has to show that the call does not happen on macOS, as for any `#[Requires]`. A caller that can reach the call on macOS is refuted there:

```php
#[Ensures('$result === true')]
public static function callsTheMethodThatMacosExcludes(): bool
{
    return self::neverCalledOnMacos();
}
```
```
Systems.php:35: The call to PhpstanContracts\Tests\Fixtures\PlatformConstants\Systems::neverCalledOnMacos() can violate its precondition #[Requires('PHP_OS_FAMILY !== "Darwin"')]. Counterexample on macOS: no parameters. It is proven on Linux and Windows. If the code never runs on macOS, set contracts.platforms.macos to false.
```

A caller that carries the same `#[Requires('PHP_OS_FAMILY !== "Darwin"')]` is proven: the exclusion goes up the chain of calls, and it is visible there. As everywhere, a call from code that is not verified is not checked (see [Limits and roadmap](limits-and-roadmap.md#what-it-does-not-guarantee)).

Preconditions on the system can also go wrong, and the message says where. When they contradict each other on some systems only, the method gets `contracts.contradictoryRequires`: `The preconditions are contradictory on Windows: no input satisfies the parameter types and #[Requires] there, so every proof would be vacuous on Windows. If the method must not be called on Windows, state it with #[Requires('PHP_OS_FAMILY !== "Windows"')]. If the code never runs on Windows, set contracts.platforms.windows to false.` When they leave no system at all, it says `The preconditions exclude every system the proofs cover`, lists the clauses with the systems each one is false on, and tells you which one to remove, or which system to turn back on.

### `match` over `PHP_OS_FAMILY`

A `match` with an arm for `'Linux'`, `'Darwin'` and `'Windows'` is proven complete on each of them. Without the arm of a system, it can throw `UnhandledMatchError` there:

```php
#[Ensures('$result === 1')]
public static function forgetsMacos(): int
{
    return match (PHP_OS_FAMILY) {
        'Linux' => 1,
        'Windows' => 1,
    };
}
```
```
SystemChecks.php:24: This match expression can throw UnhandledMatchError. Counterexample on macOS: no parameters. It is proven on Linux and Windows. If the code never runs on macOS, set contracts.platforms.macos to false.
```

The three arms are enough for the systems that the extension covers. PHP reports `'BSD'` on FreeBSD and the other BSD systems, and `'Solaris'` on Solaris, and a `match` without a `default` arm throws there. If the code can run on such a system, write a `default` arm.

### PHPDoc types that read these constants

A PHPDoc type that names one of these constants, such as `@param self::SEP $sep` or `@return self::SEP` where `SEP = DIRECTORY_SEPARATOR`, means what PHPStan says it means: the separator of any system, `'/'|'\\'`, not only the one of the system the code runs on. PHPStan checks every call against that type, and the extension proves the return value against it:

```php
public const SEP = DIRECTORY_SEPARATOR;

/** @return self::SEP */
#[Ensures('strlen($result) === 1')]
public static function returnsTheSeparator(): string
{
    return DIRECTORY_SEPARATOR;
}
```

This is weaker than "the separator of the system the code runs on": on Linux, `return '\\';` satisfies `@return self::SEP`, because `'\\'` is in the type. To prove that a method returns the separator of the system it runs on, write `#[Ensures('$result === DIRECTORY_SEPARATOR')]`, which is proven for each system. The same holds for `@param PHP_EOL $eol` (`"\n"|"\r\n"`), `value-of<>` of an enum whose case is backed by one of these constants, and `key-of<>` of a table keyed by one of them.

The extension also checks that PHPStan's reading of the constant contains the value PHP gives on each system, and it refuses the type on a system where it does not. PHPStan can read a constant otherwise than PHP computes it. With a table keyed by the separator, PHPStan reads the keys in one order, and on Windows PHP builds them in another:

```php
public const T5 = [DIRECTORY_SEPARATOR => 1, '/' => 2];

/** @param key-of<self::T5> $k */
#[Ensures('strlen($result) === 1')]
public static function takesAKeyThatPhpstanOrdersOtherwise(string $k): string
{
    return $k;
}
```
```
PhpDocTypes.php:91: Not verified on Windows: The PHPDoc type in ... reads PhpstanContracts\Tests\Fixtures\PlatformConstants\PhpDocTypes::T5, and PHPStan's reading of it, array{'/': 2, '\'?: 1}, does not include ['\\' => 1, '/' => 2], the value PHP gives it. Write the PHPDoc type itself with literals that cover the value on every system the code runs on (for key-of<> and value-of<>, list the keys or the values of every system).
```

On Linux and macOS PHP builds `['/' => 2]`, which PHPStan's reading contains, so the type is accepted there and refused on Windows only. The message does not suggest turning Windows off: writing the type with the values of every system fixes it everywhere, and that type is what PHPStan gives `key-of<self::T5>` anyway:

```php
/** @param '/'|'\\' $k */
#[Ensures('strlen($result) === 1')]
public static function takesAKeyWrittenWithLiterals(string $k): string
{
    return $k;
}
```

A type that the extension cannot model for another reason, such as `@param self::T` with `T = [PHP_OS_FAMILY => 1, 'x' => 2]`, which PHPStan reads as an array with optional keys, is refused as such types always were, with the same message on every system.

### The other built-in constants

Besides these five, a method body and a contract can read `true`, `false`, `null`, `PHP_INT_MAX`, `PHP_INT_MIN`, `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN`, `NAN` and `INF`. `PHP_INT_SIZE`, `PHP_FLOAT_DIG` and the `M_*` constants (`M_PI`, `M_E`, ...) are read through a class constant, as the message says:

```php
private const PI = M_PI;

#[Ensures('$result > 3.0')]
public static function piThroughAClassConstant(): float
{
    return self::PI;
}
```

Every other constant of PHP or of an extension is refused, and the message names the reason and says what to do. The constants whose value depends on more than the system have a message of their own:

| Constant | Why it is refused | What to do |
|---|---|---|
| `PHP_OS` | It is the name of the system PHP was compiled on, which is not always the system the code runs on. `PHP_OS_FAMILY` says the same for the three systems of the proofs. | Compare `PHP_OS_FAMILY` instead: it is `'Linux'`, `'Darwin'` or `'Windows'`. |
| `PHP_SAPI`, `PHP_CLI_PROCESS_TITLE`, `STDIN`, `STDOUT`, `STDERR` | They depend on how PHP is started (from the command line, by PHP-FPM, by a web server module), and one system runs several. | Read the value where the code runs and pass it in as a parameter. |
| `PHP_VERSION`, `PHP_VERSION_ID`, `PHP_MAJOR_VERSION`, `PHP_MINOR_VERSION`, `PHP_RELEASE_VERSION`, `PHP_EXTRA_VERSION`, `E_ALL`, `E_STRICT` | They depend on the PHP version that runs the code, and the extension does not tell PHP versions apart. | Read the value where the code runs and pass it in as a parameter. |
| `PHP_DEBUG`, `PHP_ZTS`, `PHP_BINARY`, `PHP_BINDIR`, `PHP_EXTENSION_DIR`, `PHP_MAXPATHLEN`, `PHP_BUILD_DATE`, `PHP_WINDOWS_VERSION_*` and the like | They are set by the way PHP was built and installed on the machine that runs the code. | Read the value where the code runs and pass it in as a parameter. |

Any other constant, such as `LC_CTYPE` or a flag of an extension, gets the generic message, which lists what is supported and ends with the same advice.

## What is checked automatically

Besides your contracts, every checked method must satisfy a set of safety conditions. PHP integers are not mathematical integers, so these are not optional extras: without them a proof about `$a * $b` would be wrong the moment the product wraps into a float.

| Condition | Raised when | Identifier |
|---|---|---|
| No integer overflow | `+`, `-`, `*`, unary `-`, `abs()` or `intdiv()` can leave `PHP_INT_MIN..PHP_INT_MAX` | `contracts.overflow` |
| No division by zero | the divisor of `intdiv()`, `%` or `/` can be `0` | `contracts.divisionByZero` |
| No unhandled match | a `match` without `default` can receive a value that no arm covers | `contracts.unhandledMatch` |
| Every path returns | some path reaches the end of the method without `return` | `contracts.missingReturn` |
| Valid enum value | `Status::from($v)` can receive a value that is not a backing value | `contracts.invalidEnumValue` |
| Representable cast | `(int) $float` can receive `NAN`, an infinity, or a value outside the `int` range | `contracts.invalidCast` |
| Exact quotient | an operand of `(int) ceil($a / $b)`, `(int) floor($a / $b)` or `(int) ($a / $b)` on two ints can be beyond `2 ** 53`, where PHP's float division can be off | `contracts.inexactQuotient` |
| Existing key | `$list[$i]` or `$map[$key]` can read a key that does not exist: PHP warns and yields `null` | `contracts.undefinedKey` |
| Loop bound | a `foreach` over a list that can have more elements than the proof unrolls: a limit of the proof, not a bug in the code | `contracts.loopBound` |
| String keys only | `$map[$key] = $value` on an `array<string, V>` built in the method can use a key that PHP converts to an int, such as `'0'` | `contracts.intKey` |
| Return type respected | the returned value can leave the domain of its declared type, such as a PHPDoc range or a field range of a data class | `contracts.returnType` |
| No undeclared exception | a `throw` can be reached where the [`#[Throws]`](#exceptions) declarations do not allow it | `contracts.unexpectedThrow` |
| Callee preconditions respected | a [call to another method](#calls-to-other-methods), in any file, can break one of its `#[Requires]` | `contracts.requiresViolated` |

Each condition is checked **under the path that reaches it**. In `$parts > 0 && intdiv($total, $parts) > 3` the division is only checked where `$parts > 0`, so the guard is honoured. The same holds for the arms of `?:`, `??` and `match`.

`intdiv()` and `%` follow PHP, not SQL or SMT: the quotient truncates toward zero and the remainder takes the sign of the dividend.

## Diagnostics

| Identifier | Meaning | Usual fix |
|---|---|---|
| `contracts.ensuresViolated` | An `#[Ensures]` can be false. The message carries a counterexample. | Fix the code, or the contract if the counterexample is a legitimate input. |
| `contracts.overflow` | An operation can leave the PHP `int` range. | Bound the inputs with a PHPDoc range or `#[Requires]`. |
| `contracts.divisionByZero` | A divisor can be zero. | Bound it away from zero, or guard the division. |
| `contracts.unhandledMatch` | A `match` can throw `UnhandledMatchError`. | Add the missing arm or a `default`. |
| `contracts.missingReturn` | A path ends without returning. | Return on every path. |
| `contracts.invalidEnumValue` | `from()` can throw `ValueError`. | Use `tryFrom()` for untrusted input. |
| `contracts.invalidCast` | `(int)` of a float that can be `NAN`, infinite or out of range: PHP 8.3 and 8.4 wrap the value or return 0, PHP 8.5 also raises a warning. | Bound the float, or exclude `NAN` and infinities with `#[Requires]`. |
| `contracts.inexactQuotient` | Two ints divided with `/` and rounded to an int, one of which can be beyond `2 ** 53`: PHP divides them as floats, and the result can be off by one or more. | Bound the operands with a PHPDoc range or `#[Requires]`, or use `intdiv()`. |
| `contracts.undefinedKey` | A list read `$list[$i]` or a map read `$map[$key]` whose key may not exist. | Guard the read with `$i >= 0 && $i < count($list)`, `array_key_exists($key, $map)` or `isset(...)`, or state the range with `#[Requires]`. |
| `contracts.loopBound` | A `foreach` over a list that can have more elements than the proof unrolls, where the [proof for any length](#lists-of-any-length) failed. This is a limit of the proof, not a bug in the code. | Bound the list with `#[Requires('count($list) <= 50')]`, or raise `contracts.loopUnroll`. |
| `contracts.intKey` | A write `$map[$key] = $value` to an array built in the method whose key can be a decimal number such as `'0'`: PHP stores it under the int key, so the array no longer has only string keys. | Declare the key `non-decimal-int-string`, check it with `!is_numeric($key)`, or use literal keys. |
| `contracts.returnType` | The method can return a value that its declared type excludes. | Fix the computation, or widen the declared type. |
| `contracts.unexpectedThrow` | A `throw` can be reached where no `#[Throws]` allows it, or where the `#[Throws]` declarations do not allow it; the message then lists the conditions that allow it. | Declare it with its condition, or fix the guard. |
| `contracts.throwsViolated` | The method can return although the condition of a `#[Throws]` holds. | Fix the guard, or the condition. |
| `contracts.requiresViolated` | A call from a verified method can break one of the callee's `#[Requires]`. | Guard the call, or establish the precondition first. |
| `contracts.contradictoryRequires` | No input satisfies the parameter types and `#[Requires]`, so every proof would be empty. A precondition on a [platform constant](#constants-that-depend-on-the-platform) can do that on some systems only, and the message names them. | Loosen the preconditions. |
| `contracts.unknown` | Z3 answered `unknown` within `timeoutMs`. Nothing is proven or refuted. On the method line, it means Z3 could not tell whether any input satisfies the preconditions, so the proofs of the method may be vacuous. | See [when Z3 gives up](#when-z3-gives-up). |
| `contracts.costly` | Only with `costWarnings`: the structure of the method (a loop unrolled over several divisions or modulos by a variable) makes `contracts.unknown` likely. It is a risk, not a failure, and it is not a measure of time. | Bound the list with `#[Requires('count($list) <= N')]`, simplify the arithmetic, raise `methodBudgetMs`, or ignore it by identifier with `ignoreErrors`. |
| `contracts.unsupported` | The method leaves the supported subset. | Rewrite it, or extract the pure rule into a smaller method. |
| `contracts.invalidContract` | A contract is not a string literal, is not valid PHP, or names a class that cannot be resolved. | Fix the attribute. |
| `contracts.solver` | Z3 could not be started, timed out as a whole, answered something unexpected, or reported an error in the script, which would otherwise drop an assertion in silence. | Check `z3Binary`. An error in the script is a bug of the extension: please report it. |

## Reading a counterexample

```
Pagination.php:33: Postcondition #[Ensures('$totalItems === 0 || ($result - 1) * $perPage < $totalItems')]
can be violated. Counterexample: $totalItems = 100000000, $perPage = 1000 => $result = 100001 (return at line 36).
```

- The error is reported on the line of the attribute that failed.
- The values before `=>` are the parameters on entry. These are real inputs: you can paste them into a test. In an enum or data class method, `$this` comes first: `$this = StockStatus::TemporarilyUnavailable`.
- The value after `=>` is what the method returns for them, and `(return at line N)` is the `return` statement taken.
- Z3 tends to pick values at the edge of the declared ranges, which is usually where the bug is. It may print other values that break the rule just as well, on another run or with another build.
- Safety diagnostics (overflow, division by zero, unhandled match, missing return) show the inputs only, since the method does not return normally.

Values are printed as PHP:

| Type | Printed as |
|---|---|
| `float` | `0.30000000000000004`, `1.0E+25`, `NAN`, `INF`, `-INF`, `-0.0` |
| `string` | `'.jpg'`, or `"\xC2\xA3"` when it holds bytes that are not printable ASCII |
| enum | `Currency::Gbp` |
| nullable | `null` or the value |
| data class | `Cart(subtotalCents: 0, coupon: null, currency: Currency::Usd)`, nested ones included |

An input record with more than four fields, such as a wide row of a query or a large data class, prints only the fields that the method and its contracts read, and `...` for the others: they can hold any value of their type, and the counterexample still holds, as in `$code = (object) ['global_usage_limit' => 0, ...]`.

## When Z3 gives up

Linear integer arithmetic is decidable, and Z3 settles it quickly. Multiplying two variables is **non-linear**, and non-linear integer arithmetic is undecidable in general. Most products between bounded variables are fine, as the examples show, but some statements make Z3 answer `unknown`:

```
SolverLimits.php:22: Not proven: Z3 answered "unknown" within its limit of 30000 ms for #[Ensures('$result % $perPage === 0')]. The code has a product of two variables (`($page - 1) * $perPage`) and a modulo by a variable (`$result % $perPage`), and Z3 decides non-linear arithmetic only in part. Try a longer contracts.timeoutMs or a #[Requires] that narrows the ranges.
```
The message names what made the proof expensive: the loops it unrolls with their bound, and the first product of two variables, division or modulo, and it suggests a way out.

When that happens:

1. **Bound every variable that is multiplied.** Ranges are what make products tractable.
2. **State the property as an identity.** `$result % $perPage === 0` makes Z3 reason about a remainder by a variable. Proving `$result === $perPage * ($page - 1)` says the same thing and is proved at once (see `Pagination::offset`).
3. **Split a conjunction** into several `#[Ensures]`. Each is a separate query.
4. **Lower `timeoutMs`** while iterating so that a hopeless query fails fast.
5. **Lower the bound of a loop** with `#[Requires('count($lines) <= 3')]`. Every iteration adds its own products to the proof, and a rule over 3 lines is much cheaper than one over 8. See [the proportional split](#a-discount-split-in-proportion-to-the-amounts), where 3 lines take 6 s and 8 lines are out of reach.
A check that stays `unknown` is not given up on at once. It is asked again alone, then cut by the length of the list that the loop unrolls, with several Z3 processes at the same time: [`contracts.parallelism`](getting-started.md#configuration) sets how many, and PHPStan's own workers multiply it. A method with several checks that stay `unknown` pays for that every time, so a short `timeoutMs` makes a hopeless check cheaper.

Z3 can also be stopped before it gives up. Three limits cap the time, and each has its own message:
- `contracts.methodBudgetMs` (60 s by default) caps all the Z3 time of one method. A method that reads a [platform constant](#constants-that-depend-on-the-platform) is proven once for each system that gets another proof, and these proofs share the budget, in the order Linux, macOS, Windows: the last systems run out of time first, and say `Not proven on Windows: the time budget of this method ...`. A check that it cut before it was tried in full is reported as `contracts.unknown`: `Not proven: the time budget of this method (contracts.methodBudgetMs, 60000 ms) ran out before Z3 decided #[Ensures('...')]. Raise contracts.methodBudgetMs, or set it to 0 for no limit.` The answers that Z3 printed before it was stopped are kept, and a kill that the budget did not cause is a `contracts.solver` failure, never a verdict.
- `contracts.runBudgetMs` (no limit by default) caps all the Z3 time of one PHPStan process. Once it is spent, each method that needs Z3 reports `Not verified: the solver budget of this run is exhausted (contracts.runBudgetMs is M ms), so Z3 was not asked about this method. Raise contracts.runBudgetMs, or set it to 0 for no limit. The next run starts again with a fresh budget.`
- A check that stays `unknown` after everything that is tried is remembered (`contracts.rememberUndecided`, on by default) under the same `timeoutMs`, `methodBudgetMs`, script and Z3 build. The next run does not ask again and says `Not proven: an earlier run, with the same limits (contracts.timeoutMs 10000 ms, contracts.methodBudgetMs 60000 ms), left #[Ensures('...')] undecided, so Z3 was not asked again. To try again, clear the cache directory (contracts.cacheDirectory) or change one of these limits.` A check that was not tried because a budget ran out is never remembered: the next run, with a fresh budget and the undecided checks skipped, reaches the later ones.

What Z3 decides in a time limit depends on the speed of the machine, and the memory of undecided checks is local to the cache directory. A method that is proven on one machine can be `unknown` on a slower one.

With `contracts.costWarnings`, a method whose structure makes `unknown` likely is reported before it is run, as `contracts.costly`: `This method is likely to leave checks undecided (contracts.unknown): the proof unrolls the foreach at line 30 up to 5 iterations, and the copies of the loop body hold 5 divisions or modulos by a variable (10 non-linear operations in all), which Z3 decides only in part. Predicted worst case: ...` PHPStan has no warning level, so it is an error like the others, and it is ignored by identifier: `ignoreErrors: [{ identifier: contracts.costly }]`. It predicts an order of magnitude and a risk of `unknown`, never a number of seconds.

Floating point has its own limits. The same answer appears when two float variables are multiplied, and the cost of every float operation is much higher than an integer one, division more than multiplication. See [What is slow](types.md#what-is-slow).

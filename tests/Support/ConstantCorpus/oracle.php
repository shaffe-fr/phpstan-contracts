<?php

/*
 * The PHP side of the differential test of the constant evaluator: runs entries of the generated corpus
 * in this PHP binary and prints, for each, `{index} ok {canonical}`, `{index} diag {messages}`,
 * `{index} throw {class}` or `{index} fatal {message}`. Run with `php -n`, so that no extension or ini
 * setting of the machine changes the outcome.
 *
 * Before it compiles and before it runs each entry, it writes a marker line to stderr (`\x1E`, `c` or
 * `e`, the index), so that what PHP itself prints there is charged to the entry it belongs to.
 *
 * Arguments: the corpus directory, a JSON file of entries, the index to start at, the configuration, and
 * the comma-separated indexes to skip. The configuration is
 * `lazy` (classes are compiled before the pool classes are loaded, so nothing is folded while compiling)
 * or `loaded` (the pool classes are loaded first, so PHP folds what it can while compiling the others).
 */

declare(strict_types=1);

/** What the error handler and the shutdown function share with the loop below. */
final class OracleState
{
    /** @var list<string> */
    public static array $diagnostics = [];

    public static ?int $current = null;

    /**
     * @return list<string> what the error handler received since the last reset
     */
    public static function diagnostics(): array
    {
        return self::$diagnostics;
    }
}

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
[, $directory, $entriesFile, $start, $configuration] = $arguments + [null, '', '', '0', 'lazy'];
$start = (int) $start;
// The entries a fatal error stopped in an earlier process: they are not run again.
$skip = array_fill_keys(array_map('intval', array_filter(explode(',', $arguments[5] ?? ''), static fn (string $index): bool => $index !== '')), true);

/** @var array<string, string> $classmap */
$classmap = require $directory . '/classmap.php';
spl_autoload_register(static function (string $class) use ($classmap, $directory): void {
    if (isset($classmap[$class])) {
        require_once $directory . '/' . $classmap[$class];
    }
});

/** @var list<array{id: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>, preload?: list<string>}> $entries */
$entries = json_decode((string) file_get_contents($entriesFile), true);

set_error_handler(static function (int $level, string $message): bool {
    OracleState::$diagnostics[] = $message;

    return true;
});

register_shutdown_function(static function (): void {
    if (OracleState::$current !== null) {
        $error = error_get_last();
        echo OracleState::$current, ' fatal ', base64_encode((string) ($error['message'] ?? 'exit')), "\n";
    }
});

$canonical = static function (mixed $value) use (&$canonical): string {
    return match (true) {
        is_int($value) => 'i:' . $value,
        is_float($value) => is_nan($value) ? 'd:nan' : 'd:' . bin2hex(pack('E', $value)),
        is_string($value) => 's:' . strlen($value) . ':' . base64_encode($value),
        is_bool($value) => 'b:' . (int) $value,
        $value === null => 'n',
        $value instanceof UnitEnum => 'e:' . strtolower($value::class) . '::' . $value->name,
        is_array($value) => 'a:[' . implode(',', array_map(
            static fn (int|string $key, mixed $element): string => (is_int($key) ? 'i:' . $key : 's:' . strlen($key) . ':' . base64_encode($key)) . '=>' . $canonical($element),
            array_keys($value),
            array_values($value),
        )) . ']',
        default => 'unknown:' . get_debug_type($value),
    };
};

if ($configuration === 'loaded') {
    $load = static function (string $class): void {
        class_exists($class);
    };
    foreach (['Dc\\V', 'Dc\\R', 'Dc\\E', 'Dc\\Eb', 'Dc\\Iface', 'Dc\\Ij', 'Dc\\Iother', 'Dc\\Cls', 'Dc\\Open', 'Dc\\Attr', 'Dc\\Fx\\CeV', 'Dc\\Fx\\CeW'] as $pool) {
        if (isset($classmap[$pool])) {
            $load($pool);
        }
    }
    OracleState::$diagnostics = [];
}

// Compile first, as `lazy` requires: the classes of the entries are declared before anything evaluates them.
// In `loaded`, the class-likes of the entry's program are loaded first, in dependency order, so that PHP
// folds what it can while it compiles each of them.
$compiled = [];
for ($index = $start; $index < count($entries); $index++) {
    if (isset($skip[$index])) {
        continue;
    }
    OracleState::$current = $index;
    OracleState::$diagnostics = [];
    // What PHP prints on stderr from here on (a compile warning no error handler receives, a fatal error)
    // belongs to this entry, until the next marker.
    fwrite(STDERR, "\x1Ec{$index}\n");
    try {
        if ($configuration === 'loaded') {
            foreach ($entries[$index]['preload'] ?? [] as $class) {
                class_exists($class);
            }
        }
        class_exists($entries[$index]['class']);
    } catch (Throwable $thrown) {
        $compiled[$index] = 'throw ' . $thrown::class;
        continue;
    }
    if (OracleState::diagnostics() !== []) {
        $compiled[$index] = 'diag ' . base64_encode(implode("\n", OracleState::diagnostics()));
    }
}

for ($index = $start; $index < count($entries); $index++) {
    if (isset($skip[$index])) {
        continue;
    }
    $entry = $entries[$index];
    OracleState::$current = $index;
    fwrite(STDERR, "\x1Ee{$index}\n");
    if (isset($compiled[$index])) {
        echo $index, ' ', $compiled[$index], "\n";
        continue;
    }
    OracleState::$diagnostics = [];
    try {
        $value = match ($entry['kind']) {
            // Compiled code, as a read in a method body: constant() takes another path for enums.
            'const' => eval('return \\' . $entry['class'] . '::' . $entry['member'] . ';'),
            'compile' => 0,
            'from' => $entry['class']::tryFrom($entry['arg'] ?? 0),
            'fromStrict' => $entry['class']::from($entry['arg'] ?? 0),
            'value' => eval('return \\' . $entry['class'] . '::' . $entry['member'] . '->value;'),
            'call' => (static fn (string $class, string $method): mixed => $class::$method())($entry['class'], $entry['member']),
            'new' => (static function () use ($entry): array {
                $object = new $entry['class']();
                $values = [];
                foreach ($entry['props'] ?? [] as $property) {
                    $values[$property] = $object->$property;
                }

                return $values;
            })(),
            default => throw new LogicException('Unknown entry kind ' . $entry['kind']),
        };
    } catch (Throwable $thrown) {
        echo $index, ' throw ', $thrown::class, "\n";
        continue;
    }
    echo $index, OracleState::diagnostics() === [] ? ' ok ' . $canonical($value) : ' diag ' . base64_encode(implode("\n", OracleState::diagnostics())), "\n";
}
OracleState::$current = null;

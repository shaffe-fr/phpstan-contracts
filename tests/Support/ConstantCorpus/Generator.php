<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support\ConstantCorpus;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PhpstanContracts\Tests\Support\MalformedUnicodeEscape;
use ReflectionClass;
use RuntimeException;

/**
 * Writes the programs of the differential test of {@see \PhpstanContracts\Translate\ConstantEvaluator}:
 * initializers drawn from the grammar of the evaluator, over a pool of boundary values, each with the
 * access that reads it. The families follow section 5.2 of the slice 11 design:
 *
 * - P1: every binary and unary operator over every pair of pool values, `self::` operands declared before
 *   and after the reader, literals (with overflowing and random ones) and built-in constants;
 * - P2: arrays of length 0 to 2 from every item form, a sample of length 3, and `+` of two arrays;
 * - P3: reads of keys, plain and under `??`;
 * - P4: 28 declared types x 21 values, read directly, through a table, through `===`, as a property
 *   default with `new`, as a parameter default with a call, and written as a literal;
 * - P5: backed and pure enums, read by case, by constant, by `from()`/`tryFrom()` with a present and a
 *   missing value, by `->value` and from inside another initializer;
 * - P6: scopes (`self::`, `parent::`, interfaces, traits, visibility, cycles), compile-time shapes in every
 *   context of a file, the syntax pass against PHP's compiler (every node class it accepts and every
 *   condition under which it refuses one, in every context), top-level statements, class linking, declaration order, `new`, and the rules that
 *   only a whole program reaches;
 * - P7: random programs of up to four class-likes with expressions of depth up to four over every
 *   production, the ternary and `?:` included;
 * - P8: every constant and enum of the rule fixtures of `tests/Fixtures/ConstantEvaluation`.
 *
 * Every class-like of a program is in a file of its own in `lazy/`, named after it, in the namespace `Dc`.
 * A program of several class-likes is also written to one file of `single/`, in dependency order, in the
 * namespace `Dc\S`, and read again there (configuration V3). Programs that cannot stop PHP while it
 * compiles a file share classes (non-enum constants are lazy). Every class-like is listed in
 * `classmap.php`. The corpus is the same for a given seed and size on every platform.
 */
final class Generator
{
    public const NAMESPACE = 'Dc';

    public const SINGLE = 'Dc\\S';

    /** @var list<string> the pool of values, as PHP source */
    public const POOL = ['0', '1', '-1', 'PHP_INT_MAX', 'PHP_INT_MIN', '0.0', '-0.0', '1.5', '-1.5', 'NAN', 'INF', "''", "'1'", "'a'", "' 1'", 'true', 'null', '[1]', '[NAN]', '[1 => [NAN]]'];

    /** @var list<string> */
    public const BINARY = ['+', '-', '*', '/', '%', '**', '&', '|', '^', '<<', '>>', '.', '===', '!==', '==', '!=', '<', '<=', '>', '>=', '<=>', '&&', '||', 'and', 'or', 'xor', '??'];

    /** The families whose evaluator outcomes the golden file pins (P1 to P6). */
    public const GOLDEN_FAMILIES = ['p1', 'p1e', 'p1s', 'p1u', 'p1l', 'p1c', 'p1n', 'p2', 'p2-3', 'p2+', 'p3', 'p4', 'p5', 'p6'];

    public const DEFAULT_SEED = 20261216;


    public const DEFAULT_RANDOM_PROGRAMS = 300;

    private const MAX_ENTRIES = 40_000;

    private const KEYS = ['-5', '-1', '0', '1', 'PHP_INT_MAX - 1', 'PHP_INT_MAX', "'1'", "'01'", "'-0'", "'a'", 'true', 'false', 'null', '1.5', '2.0', '[1]'];

    private const SPREADS = ['[]', "['x']", "[PHP_INT_MAX => 'x']", "['k' => 'x']", "[-3 => 'x']", "'s'"];

    /** The declared types of P4: scalars, unions, nullables, enums and their interfaces, a class, an intersection and a DNF type. */
    private const TYPES = ['int', 'float', 'string', 'bool', 'true', 'false', 'null', 'array', 'iterable', 'object', 'mixed', '?int', '?float', '?string', 'int|float', 'float|string', 'int|string', 'string|bool', 'E', '?E', 'self', '\\UnitEnum', '\\BackedEnum', 'Iface', 'Iother', 'Cls', 'Iface&Ij', '(Iface&Ij)|null'];

    /** The pool classes every program may read; `single/` files import them. */
    private const POOL_CLASSES = ['V', 'E', 'Eb', 'R', 'Iface', 'Ij', 'Iother', 'Cls', 'Attr', 'Open'];

    /**
     * The contexts of a constant expression in which the syntax-pass family writes each form, next to the
     * read class: a member of the read class, without and with a parent, a sibling class, an interface, an
     * enum and a trait of the same file, a property default, a parameter default of a method, of a function
     * and of a closure, an attribute argument of a method and of the read class, and a global constant.
     */
    public const SYNTAX_TEMPLATES = [
        'member' => "final class %1\$s\n{\n    public const A = 1;\n    public const S = %2\$s;\n}\n",
        'member-parent' => "final class %1\$s extends Open\n{\n    public const A = 1;\n    public const S = %2\$s;\n}\n",
        'sibling' => "final class %1\$s\n{\n    public const A = 1;\n}\n\nfinal class %1\$sOther\n{\n    public const S = %2\$s;\n}\n",
        'interface' => "final class %1\$s\n{\n    public const A = 1;\n}\n\ninterface %1\$sIface\n{\n    public const S = %2\$s;\n}\n",
        'enum' => "final class %1\$s\n{\n    public const A = 1;\n}\n\nenum %1\$sEnum\n{\n    case X;\n\n    public const S = %2\$s;\n}\n",
        'trait' => "final class %1\$s\n{\n    public const A = 1;\n}\n\ntrait %1\$sTrait\n{\n    public const S = %2\$s;\n}\n",
        'property' => "final class %1\$s\n{\n    public const A = 1;\n    public \$p = %2\$s;\n}\n",
        'parameter' => "final class %1\$s\n{\n    public const A = 1;\n\n    public static function m(\$p = %2\$s): mixed\n    {\n        return \$p;\n    }\n}\n",
        'attribute' => "final class %1\$s\n{\n    public const A = 1;\n\n    #[Attr(%2\$s)]\n    public static function m(): void\n    {\n    }\n}\n",
        'class-attribute' => "#[Attr(%2\$s)]\nfinal class %1\$s\n{\n    public const A = 1;\n}\n",
        'function' => "final class %1\$s\n{\n    public const A = 1;\n}\n\nfunction %1\$sFn(\$p = %2\$s): mixed\n{\n    return \$p;\n}\n",
        'closure' => "final class %1\$s\n{\n    public const A = 1;\n\n    public static function m(): \\Closure\n    {\n        return static fn (\$p = %2\$s): mixed => \$p;\n    }\n}\n",
        'global' => "const G_%1\$s = %2\$s;\n\nfinal class %1\$s\n{\n    public const A = 1;\n}\n",
    ];

    private const SHARED_SIZE = 400;

    /** @var array<string, string> relative file => contents */
    private array $files = [];

    /** @var array<string, string> class => relative file */
    private array $classes = [];

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    /** @var array<string, list<string>> shared family => its constants as `NAME = expr` */
    private array $shared = [];

    public function __construct(
        private readonly int $seed = self::DEFAULT_SEED,
        private readonly int $randomPrograms = self::DEFAULT_RANDOM_PROGRAMS,
    ) {
    }

    /**
     * @return array{array<string, string>, array<string, string>, list<array<string, mixed>>, list<string>}
     *         files, classmap, entries, the files whose class constants share a class
     */
    public function generate(string $fixtureDirectory): array
    {
        $this->pool();
        $this->binary();
        $this->unary();
        $this->selfOperands();
        $this->literals();
        $this->arrays();
        $this->arraysOfThree();
        $this->plus();
        $this->reads();
        $this->typed();
        $this->enums();
        $this->scopes();
        $this->shapes();
        $this->syntaxPass();
        $this->topLevel();
        $this->linking();
        $this->declarationOrder();
        $this->instantiation();
        $this->programRules();
        $this->random();
        $this->fixtures($fixtureDirectory);
        $sharedFiles = $this->flushShared();
        if (count($this->entries) > self::MAX_ENTRIES) {
            throw new RuntimeException(sprintf('The corpus has %d entries, over the limit of %d.', count($this->entries), self::MAX_ENTRIES));
        }
        $ids = array_column($this->entries, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Two entries of the corpus have the same id: ' . implode(', ', array_keys(array_filter(array_count_values($ids), static fn (int $n): bool => $n > 1))));
        }

        return [$this->files, $this->classes, $this->entries, $sharedFiles];
    }

    // ----- P1 -----

    private function pool(): void
    {
        $constants = [];
        foreach (self::POOL as $index => $value) {
            $constants[] = sprintf('public const V%d = %s;', $index, $value);
        }
        $this->classFile('V', "final class V\n{\n    " . implode("\n    ", $constants) . "\n}\n");
        $this->classFile('E', "enum E implements Iface, Ij\n{\n    case A;\n    case B;\n}\n");
        $this->classFile('Eb', "enum Eb: int\n{\n    case A = 1;\n}\n");
        $this->classFile('Iface', "interface Iface\n{\n}\n");
        $this->classFile('Ij', "interface Ij\n{\n}\n");
        $this->classFile('Iother', "interface Iother\n{\n}\n");
        $this->classFile('Cls', "final class Cls\n{\n}\n");
        $this->classFile('Open', "class Open\n{\n}\n");
        $this->classFile('Attr', "#[\\Attribute(\\Attribute::TARGET_ALL)]\nfinal class Attr\n{\n    public function __construct(mixed \$value = null)\n    {\n    }\n}\n");
        // Global constants PHPStan knows of, in a file no entry includes: PHP never defines them.
        // `Dc\Sub` declares constants named like built-in ones, which a qualified name reads instead of them.
        $this->files['lazy/globals.php'] = self::header(self::NAMESPACE) . "const GC = 1;\nconst M_SQRT3 = 1.0;\n\nnamespace Dc\\Sub;\n\nconst PHP_INT_MAX = 5;\nconst INF = 1.0;\n";
    }

    private function binary(): void
    {
        foreach (self::BINARY as $op) {
            foreach (array_keys(self::POOL) as $i) {
                foreach (array_keys(self::POOL) as $j) {
                    $this->constant('p1', sprintf('(V::V%d %s V::V%d)', $i, $op, $j));
                }
            }
            if (in_array($op, ['===', '!==', '==', '??'], true)) {
                foreach (array_keys(self::POOL) as $i) {
                    $this->constant('p1e', sprintf('(E::A %s V::V%d)', $op, $i));
                    $this->constant('p1e', sprintf('(V::V%d %s E::A)', $i, $op));
                }
            }
        }
        // The same constant twice: PHP compares an array with itself by pointer.
        foreach ([17, 18, 19] as $i) {
            $this->constant('p1e', sprintf('(V::V%d === V::V%d)', $i, $i));
        }
    }

    private function unary(): void
    {
        foreach (['-', '+', '~', '!'] as $op) {
            foreach (array_keys(self::POOL) as $i) {
                $this->constant('p1u', sprintf('%s(V::V%d)', $op, $i));
            }
        }
        foreach (['E::A->name', 'Eb::A->value', 'E::A->value', 'Eb::A->name'] as $expr) {
            $this->constant('p1u', $expr);
        }
    }

    /**
     * `self::` operands with a literal value, declared before the reader (PHP can fold the reader while it
     * compiles the class) and after it (PHP evaluates the reader when it is first read).
     */
    private function selfOperands(): void
    {
        $operations = ['-%s', '+%s', '~%s', '!%s', '%s + %s', '%s - %s', '%s * %s', '%s . %s'];
        foreach ($operations as $o => $operation) {
            foreach (self::POOL as $i => $literal) {
                $name = sprintf('Ps%d_%d', $o, $i);
                $before = sprintf($operation, 'self::B', 'self::B');
                $after = sprintf($operation, 'self::D', 'self::D');
                $this->program('p1s', $name, [$name => "final class {$name}\n{\n    public const B = {$literal};\n    public const A = {$before};\n    public const C = {$after};\n    public const D = {$literal};\n}\n"], [
                    ['const', $name, 'A'],
                    ['const', $name, 'C'],
                ]);
            }
        }
    }

    private function literals(): void
    {
        $literals = ['0x7FFFFFFFFFFFFFFF', '0x8000000000000000', '0b' . str_repeat('1', 63), '0b' . str_repeat('1', 64), '0b1' . str_repeat('0', 64), '0777', '0o17',
            '077777777777777777777777', '0o7777777777777777777777777', '1_000', '0x1_0000_0000_0000_0000', '1e3', '.5', '1.', '9223372036854775807', '9223372036854775808',
            '"\\x41\\u{1F600}\\101\\e\\$\\v\\f"', "'\\\\u{zz}'", '"\\\\u{zz}"', '"\\u41"', "'\\\\'", "'a\\'b'", '"\\0"', "<<<X\n      a\n        b\n      X", "<<<'X'\n  \\u{zz}\n  X", "<<<X\n  \\t\\x41\n  X"];
        foreach ($literals as $literal) {
            $this->constant('p1l', $literal);
        }
        foreach (['PHP_INT_MAX', 'PHP_INT_MIN', 'PHP_INT_SIZE', 'PHP_FLOAT_EPSILON', 'PHP_FLOAT_MAX', 'PHP_FLOAT_MIN', 'PHP_FLOAT_DIG', 'NAN', 'INF', 'M_PI', 'M_E', 'M_LOG2E', 'M_LOG10E', 'M_LN2', 'M_LN10', 'M_PI_2', 'M_PI_4', 'M_1_PI', 'M_2_PI', 'M_2_SQRTPI', 'M_SQRT2', 'M_SQRT1_2', 'M_LNPI', 'M_EULER', 'M_SQRTPI', 'M_SQRT3', '\\M_PI', 'PHP_EOL', 'PHP_OS', 'E_ALL', '\\PHP_INT_MAX', 'true', 'FALSE', '\\null',
            // Qualified, relative and fully qualified names that end in a built-in name: PHP reads them in
            // their namespace only. `Dc\Sub` declares some for PHPStan, none for PHP; nothing declares `Nope`.
            '\\Nope\\PHP_INT_MAX', '\\Nope\\M_PI', 'Sub\\PHP_INT_MAX', 'Sub\\INF', 'Sub\\NAN', 'namespace\\NAN', 'namespace\\Sub\\M_E',
            '\\Dc\\Sub\\PHP_INT_MAX', '\\Dc\\PHP_FLOAT_EPSILON', '\\Nope\\PHP_EOL', '-Sub\\INF', '\\INF',
            // A keyword written relative or qualified is a constant of that namespace, which PHP throws for here.
            'namespace\\true', 'Sub\\null',
            // The constants modelled per platform, alone and in the productions of the grammar, and one entry
            // that reads another constant on each platform.
            'DIRECTORY_SEPARATOR', 'PATH_SEPARATOR', 'PHP_OS_FAMILY', 'PHP_SHLIB_SUFFIX', '\\PHP_EOL', "DIRECTORY_SEPARATOR . 'tmp'",
            'PHP_EOL . PHP_EOL', 'PHP_EOL === "\\r\\n"',
            "PHP_OS_FAMILY === 'Windows' ? DIRECTORY_SEPARATOR : PATH_SEPARATOR", "['so' => 1, 'dll' => 2][PHP_SHLIB_SUFFIX]",
            // One constant of each refused family, and a name no constant has.
            'PHP_SAPI', 'PHP_VERSION', 'PHP_ZTS', '\\php_eol',
            // Names that end in a modelled constant but that PHP reads in a namespace only.
            'Nope\\PHP_EOL', 'namespace\\PHP_EOL', '\\Nope\\PHP_OS_FAMILY', '\\Nope\\DIRECTORY_SEPARATOR', '\\Nope\\PHP_OS'] as $constant) {
            $this->constant('p1c', $constant);
        }
        // An array key the file check cannot evaluate refuses the whole file, so this one has a class of its own.
        $this->own('p1c', 'Qk', "final class Qk\n{\n    public const A = 1;\n    public const B = [\\Nope\\PHP_INT_MAX => 1];\n    public const C = [Sub\\INF => 1];\n}\n", ['A', 'B', 'C']);
        // The file check computes the keys of a file's arrays, so keys read per platform make every read of
        // that file one per platform: they have a class of their own.
        $this->own('p1c', 'Qpk', "final class Qpk\n{\n    public const A = 1;\n    public const B = [PHP_OS_FAMILY => 1, 'Linux' => 2];\n    public const C = [PHP_EOL => 'eol', \"\\n\" => 'lf'];\n}\n", ['A', 'B', 'C']);
        mt_srand($this->seed);
        for ($n = 0; $n < 400; $n++) {
            $digits = match ($n % 4) {
                0 => '0x' . self::randomDigits('0123456789abcdef', mt_rand(16, 40), '89abcdef'),
                1 => '0b1' . self::randomDigits('01', mt_rand(63, 140), '01'),
                2 => '0o' . self::randomDigits('01234567', mt_rand(22, 50), '1234567'),
                default => '0' . self::randomDigits('01234567', mt_rand(22, 50), '1234567'),
            };
            if ($n % 5 === 0) {
                $digits = substr($digits, 0, 4) . '_' . substr($digits, 4);
            }
            $this->constant('p1n', $digits);
        }
        // An octal escape over \377 warns when the file is compiled, on stderr only; a rejected escape stops the
        // file with a parse error.
        $this->own('p1l', 'Octal', "final class Octal\n{\n    public const A = 1;\n    public const B = \"\\400\";\n}\n", ['A', 'B']);
        foreach (['"\\u{zz}"', '"\\u{}"', '"\\u{ 41}"', "<<<X\n  \\u{zz}\n  X"] as $n => $bad) {
            $this->own('p1l', 'Esc' . $n, "final class Esc{$n}\n{\n    public const A = 1;\n    public const B = {$bad};\n}\n", ['A']);
        }
    }

    private static function randomDigits(string $alphabet, int $length, string $first): string
    {
        $digits = $first[mt_rand(0, strlen($first) - 1)];
        for ($i = 1; $i < $length; $i++) {
            $digits .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $digits;
    }

    // ----- P2, P3 -----

    /**
     * The 23 item forms of P2, each with whether PHP can stop the whole file on it while compiling.
     *
     * @return list<array{string, bool}>
     */
    private static function itemForms(): array
    {
        $forms = [];
        foreach (self::KEYS as $key) {
            $forms[] = [$key . ' => %s', in_array($key, ['[1]', 'null', '1.5'], true)];
        }
        $forms[] = ['%s', false];
        foreach (self::SPREADS as $spread) {
            $forms[] = ['...' . $spread, $spread === "'s'"];
        }

        return $forms;
    }

    /**
     * @param array{string, bool} $form
     */
    private static function item(array $form, int $position): string
    {
        return str_contains($form[0], '%s') ? sprintf($form[0], "'v{$position}'") : $form[0];
    }

    private function arrays(): void
    {
        $forms = self::itemForms();
        $programs = [['[]', false]];
        foreach ($forms as $a) {
            $programs[] = ['[' . self::item($a, 0) . ']', $a[1]];
            foreach ($forms as $b) {
                $programs[] = ['[' . self::item($a, 0) . ', ' . self::item($b, 1) . ']', $a[1] || $b[1]];
            }
        }
        $this->arrayPrograms('p2', 'Arr', $programs);
    }

    /**
     * Arrays of length 3, sampled with the corpus seed from the 12,167 programs over the same forms.
     */
    private function arraysOfThree(): void
    {
        $forms = self::itemForms();
        $count = count($forms);
        mt_srand($this->seed + 3);
        $seen = [];
        $programs = [];
        while (count($programs) < 2000) {
            $pick = [mt_rand(0, $count - 1), mt_rand(0, $count - 1), mt_rand(0, $count - 1)];
            $key = implode(',', $pick);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items = [];
            $risky = false;
            foreach ($pick as $position => $form) {
                $items[] = self::item($forms[$form], $position);
                $risky = $risky || $forms[$form][1];
            }
            $programs[] = ['[' . implode(', ', $items) . ']', $risky];
        }
        $this->arrayPrograms('p2-3', 'Arr3_', $programs);
    }

    /**
     * `+` of two arrays of length 0 or 1, over every item form.
     */
    private function plus(): void
    {
        $forms = self::itemForms();
        $arrays = [['[]', false]];
        foreach ($forms as $form) {
            $arrays[] = ['[' . self::item($form, 0) . ']', $form[1]];
        }
        $programs = [];
        foreach ($arrays as $a) {
            foreach ($arrays as $b) {
                $programs[] = [$a[0] . ' + ' . str_replace("'v0'", "'w0'", $b[0]), $a[1] || $b[1]];
            }
        }
        $this->arrayPrograms('p2+', 'Plus', $programs);
    }

    /**
     * @param list<array{string, bool}> $programs
     */
    private function arrayPrograms(string $family, string $prefix, array $programs): void
    {
        foreach ($programs as $n => [$expr, $risky]) {
            if ($risky) {
                $this->own($family, $prefix . $n, "final class {$prefix}{$n}\n{\n    public const C = {$expr};\n}\n", ['C']);
            } else {
                $this->constant($family, $expr);
            }
        }
    }

    private function reads(): void
    {
        $containers = ["[1, 2]", "['a' => 1]", "[-5 => 'x', 'y']", "[]", "[1 => [2 => 3]]", "['' => 1]", "[true]", "[null]", "'abc'", '5', 'null', 'E::A', "[1 => null]", "['k' => ['j' => 1]]", '[NAN]', '1.5'];
        $keys = ['0', '1', '2', '-5', '-4', "'a'", "'1'", "'01'", "''", 'true', 'false', 'null', '1.5', 'PHP_INT_MAX', "'x'", '[1]', 'E::A', '-1'];
        $constants = [];
        foreach ($containers as $c => $container) {
            $constants[] = sprintf('public const C%d = %s;', $c, $container);
        }
        foreach ($keys as $k => $key) {
            $constants[] = sprintf('public const K%d = %s;', $k, $key);
        }
        $this->classFile('R', "final class R\n{\n    " . implode("\n    ", $constants) . "\n}\n");
        foreach (array_keys($containers) as $c) {
            foreach (array_keys($keys) as $k) {
                $this->constant('p3', sprintf('R::C%d[R::K%d]', $c, $k));
                $this->constant('p3', sprintf("R::C%d[R::K%d] ?? 'd'", $c, $k));
            }
        }
        foreach ([0, 2, 4, 9, 12, 13] as $c) {
            foreach ([0, 1, 2, 5, 11, 14] as $k1) {
                foreach ([0, 1, 2, 5, 11, 14] as $k2) {
                    $this->constant('p3', sprintf("R::C%d[R::K%d][R::K%d] ?? 'd'", $c, $k1, $k2));
                }
            }
        }
    }

    // ----- P4 -----

    private function typed(): void
    {
        $values = [...array_map(static fn (int $i): string => 'V::V' . $i, array_keys(self::POOL)), 'E::A'];
        $literals = [...self::POOL, 'E::A'];
        foreach (self::TYPES as $t => $type) {
            $enumHost = $type === 'self';
            $typeValues = $enumHost ? [...$values, 'self::Z'] : $values;
            foreach ($typeValues as $v => $value) {
                $suffix = sprintf('%d_%d', $t, $v);
                $literal = $literals[$v] ?? $value;
                $open = $enumHost ? "enum %s: string implements Iface\n{\n    case Z = 'z';\n" : "final class %s\n{\n";
                $constant = "Ty{$suffix}";
                $reader = "Tr{$suffix}";
                $this->program('p4', $constant, [
                    $constant => sprintf($open, $constant) . "    public const {$type} C = {$value};\n}\n",
                ], [['const', $constant, 'C']]);
                $this->program('p4', $reader, [
                    $constant => sprintf($open, $constant) . "    public const {$type} C = {$value};\n}\n",
                    $reader => "final class {$reader}\n{\n    public const T = [{$constant}::C];\n    public const B = {$constant}::C === {$value};\n}\n",
                ], [['const', $reader, 'T'], ['const', $reader, 'B']], separate: false, group: $constant);
                $this->program('p4', "Tl{$suffix}", ["Tl{$suffix}" => sprintf($open, "Tl{$suffix}") . "    public const {$type} C = {$literal};\n}\n"], [['const', "Tl{$suffix}", 'C']]);
                $this->program('p4', "Tf{$suffix}", ["Tf{$suffix}" => sprintf($open, "Tf{$suffix}") . "    public static function m({$type} \$x = {$value}): mixed\n    {\n        return \$x;\n    }\n}\n"], [['call', "Tf{$suffix}", 'm']]);
                if (!$enumHost) {
                    $this->program('p4', "Tp{$suffix}", ["Tp{$suffix}" => "final class Tp{$suffix}\n{\n    public {$type} \$p = {$value};\n}\n"], [['new', "Tp{$suffix}", '', ['props' => ['p']]]]);
                }
            }
        }
        // A declared type that names a class PHPStan cannot find.
        $this->program('p4', 'TyMissing', ['TyMissing' => "final class TyMissing\n{\n    public const MissingClass C = E::A;\n}\n"], [['const', 'TyMissing', 'C']]);
        // Typed members of a constant modelled per platform: one fits everywhere, one nowhere, one on Windows only.
        $this->program('p4', 'TyPlatform', ['TyPlatform' => "final class TyPlatform\n{\n    public const string S = DIRECTORY_SEPARATOR;\n    public const ?string N = PHP_EOL;\n}\n"], [['const', 'TyPlatform', 'S'], ['const', 'TyPlatform', 'N']]);
        $this->program('p4', 'TyPlatformInt', ['TyPlatformInt' => "final class TyPlatformInt\n{\n    public const int I = PHP_EOL;\n}\n"], [['const', 'TyPlatformInt', 'I']]);
        $this->program('p4', 'TyPlatformWindows', ['TyPlatformWindows' => "final class TyPlatformWindows\n{\n    public const int W = PHP_OS_FAMILY === 'Windows' ? 'a' : 1;\n}\n"], [['const', 'TyPlatformWindows', 'W']]);
        $this->program('p4', 'TyPlatformProperty', ['TyPlatformProperty' => "final class TyPlatformProperty\n{\n    public string \$p = PATH_SEPARATOR;\n}\n"], [['new', 'TyPlatformProperty', '', ['props' => ['p']]]]);
        $this->program('p4', 'TyPlatformParameter', ['TyPlatformParameter' => "final class TyPlatformParameter\n{\n    public static function m(string \$x = PHP_SHLIB_SUFFIX): mixed\n    {\n        return \$x;\n    }\n}\n"], [['call', 'TyPlatformParameter', 'm']]);
    }

    // ----- P5 -----

    private function enums(): void
    {
        foreach (['int', 'string'] as $b => $backing) {
            $other = $backing === 'int' ? '7' : "'b'";
            $present = $backing === 'int' ? 7 : 'b';
            $missing = $backing === 'int' ? 999 : 'zz';
            foreach (array_keys(self::POOL) as $i) {
                $name = "En{$b}_{$i}";
                $this->program('p5', $name, [$name => "enum {$name}: {$backing}\n{\n    case A = V::V{$i};\n    case B = {$other};\n    public const K = 1;\n}\n"], [
                    ['const', $name, 'A'],
                    ['const', $name, 'B'],
                    ['const', $name, 'K'],
                    ['from', $name, 'tryFrom', ['arg' => $present]],
                    ['from', $name, 'tryFrom', ['arg' => $missing]],
                    ['fromStrict', $name, 'from', ['arg' => $present]],
                    ['fromStrict', $name, 'from', ['arg' => $missing]],
                    ['value', $name, 'A'],
                    ['value', $name, 'B'],
                ]);
                $name = "Ek{$b}_{$i}";
                $reader = "Ekr{$b}_{$i}";
                $this->program('p5', $name, [
                    $name => "enum {$name}: {$backing}\n{\n    case A = self::K;\n    case B = {$other};\n    public const K = V::V{$i};\n    public const C = self::B->value;\n}\n",
                    $reader => "final class {$reader}\n{\n    public const C = {$name}::B->value;\n    public const D = [{$name}::B->name => {$name}::B];\n    public const E = {$name}::B === {$name}::B;\n    public const F = {$name}::A->value;\n}\n",
                ], [
                    ['from', $name, 'tryFrom', ['arg' => $present]],
                    ['const', $name, 'C'],
                    ['const', $reader, 'C'],
                    ['const', $reader, 'D'],
                    ['const', $reader, 'E'],
                    ['const', $reader, 'F'],
                ]);
            }
        }
        foreach ([0, 1, 2, -1] as $n => $offset) {
            $name = "Eo{$n}";
            $this->program('p5', $name, [$name => "enum {$name}: int\n{\n    case A = Eb::A->value + {$offset};\n    case B = 2;\n}\n"], [['from', $name, 'tryFrom', ['arg' => 2]], ['value', $name, 'A']]);
        }
        $this->program('p5', 'Dup', ['Dup' => "enum Dup: int\n{\n    case A = 1;\n    case B = V::V1;\n}\n"], [['const', 'Dup', 'A'], ['from', 'Dup', 'tryFrom', ['arg' => 1]]]);
        $this->program('p5', 'DupS', ['DupS' => "enum DupS: string\n{\n    case A = 'a';\n    case B = 'a' . '';\n}\n"], [['const', 'DupS', 'A'], ['from', 'DupS', 'tryFrom', ['arg' => 'a']]]);
        foreach (['1 % 0', '[1][5]', 'V::V9 < 1', "'a' . 1.5", 'PHP_EOL', 'self::A', '1.5', '[1]'] as $n => $member) {
            $name = "Ef{$n}";
            $this->program('p5', $name, [$name => "enum {$name}: int\n{\n    case A = 1;\n    case B = 2;\n    public const F = {$member};\n}\n"], [
                ['from', $name, 'tryFrom', ['arg' => 1]],
                ['value', $name, 'A'],
                ['const', $name, 'A'],
                ['const', $name, 'F'],
            ]);
        }
        $this->program('p5', 'Ed', ['Ed' => "enum Ed: int\n{\n    #[\\Deprecated]\n    case A = 1;\n    case B = 2;\n}\n"], [['const', 'Ed', 'A'], ['const', 'Ed', 'B'], ['from', 'Ed', 'tryFrom', ['arg' => 2]], ['value', 'Ed', 'B']]);
        $this->program('p5', 'Edc', [
            'Edc' => "final class Edc\n{\n    #[\\Deprecated]\n    public const D = 1;\n    public const E = 2;\n}\n",
            'Edr' => "final class Edr\n{\n    public const R = Edc::D;\n    public const S = Edc::E;\n}\n",
        ], [['const', 'Edc', 'D'], ['const', 'Edc', 'E'], ['const', 'Edr', 'R'], ['const', 'Edr', 'S']]);
        foreach ([0, 1, 5, 7, 12, 17] as $i) {
            $this->program('p5', "Es{$i}", [
                "Eq{$i}" => "interface Eq{$i}\n{\n    public const I = V::V{$i};\n}\n",
                "Er{$i}" => "trait Er{$i}\n{\n    public const T = V::V{$i};\n}\n",
                "Es{$i}" => "enum Es{$i}: string implements Eq{$i}\n{\n    use Er{$i};\n\n    case A = 'a';\n    public const C = self::I;\n    public const D = self::T;\n}\n",
            ], [['from', "Es{$i}", 'tryFrom', ['arg' => 'a']], ['const', "Es{$i}", 'C'], ['const', "Es{$i}", 'D'], ['const', "Es{$i}", 'I'], ['const', "Eq{$i}", 'I'], ['value', "Es{$i}", 'A']]);
            $this->program('p5', "Ep{$i}", ["Ep{$i}" => "enum Ep{$i}\n{\n    case A;\n    case B;\n    public const K = V::V{$i};\n    public const L = self::A;\n}\n"], [['const', "Ep{$i}", 'K'], ['const', "Ep{$i}", 'L'], ['const', "Ep{$i}", 'A'], ['value', "Ep{$i}", 'A']]);
        }
        foreach (['int' => 1, 'string' => 'a'] as $backing => $arg) {
            $name = 'E0' . $backing;
            $this->program('p5', $name, [$name => "enum {$name}: {$backing}\n{\n}\n"], [['from', $name, 'tryFrom', ['arg' => $arg]], ['fromStrict', $name, 'from', ['arg' => $arg]]]);
        }
        $this->program('p5', 'E0p', ['E0p' => "enum E0p\n{\n    public const K = 1;\n}\n"], [['const', 'E0p', 'K']]);
        // A case that has the name of a constant of an interface or a trait of the enum.
        foreach (['5', '1 % 0'] as $n => $value) {
            $this->program('p5', "Ecn{$n}", [
                "Ec{$n}" => "interface Ec{$n}\n{\n    public const A = {$value};\n}\n",
                "Ecn{$n}" => "enum Ecn{$n}: int implements Ec{$n}\n{\n    case A = 1;\n    case B = 2;\n}\n",
            ], [['from', "Ecn{$n}", 'tryFrom', ['arg' => 1]], ['value', "Ecn{$n}", 'A'], ['const', "Ecn{$n}", 'A'], ['const', "Ecn{$n}", 'B']]);
        }
        $this->program('p5', 'Ecg', [
            'Ecgi' => "interface Ecgi\n{\n    public const C = 1 % 0;\n}\n",
            'Ecg' => "enum Ecg: int implements Ecgi\n{\n    case A = 1;\n}\n",
        ], [['from', 'Ecg', 'tryFrom', ['arg' => 1]], ['value', 'Ecg', 'A'], ['const', 'Ecg', 'A']]);
        $this->program('p5', 'Ecu', [
            'Ect' => "trait Ect\n{\n    public const A = 1;\n}\n",
            'Ecu' => "enum Ecu: int\n{\n    use Ect;\n\n    case A = 1;\n}\n",
        ], [['from', 'Ecu', 'tryFrom', ['arg' => 1]], ['const', 'Ecu', 'A']]);
        // Backing values modelled per platform; the second enum has two equal cases on Linux and macOS only.
        $this->program('p5', 'Eplat', ['Eplat' => "enum Eplat: string\n{\n    case Dir = DIRECTORY_SEPARATOR;\n    case Path = PATH_SEPARATOR;\n}\n"], [
            ['from', 'Eplat', 'tryFrom', ['arg' => '/']],
            ['value', 'Eplat', 'Dir'],
            ['value', 'Eplat', 'Path'],
        ]);
        $this->program('p5', 'Eplatd', ['Eplatd' => "enum Eplatd: string\n{\n    case Eol = PHP_EOL;\n    case Lf = \"\\n\";\n}\n"], [
            ['from', 'Eplatd', 'tryFrom', ['arg' => "\n"]],
            ['value', 'Eplatd', 'Lf'],
        ]);
        $this->program('p5', 'Inner', ['Inner' => "final class Inner\n{\n    public const C = [Eb::A->value => 'one'];\n    public const D = Eb::A;\n    public const F = Eb::A->name;\n}\n"], [['const', 'Inner', 'C'], ['const', 'Inner', 'D'], ['const', 'Inner', 'F']]);
    }

    // ----- P6 -----

    private function scopes(): void
    {
        foreach (array_keys(self::POOL) as $a) {
            $b = ($a + 7) % count(self::POOL);
            $this->program('p6', "Sc{$a}", [
                "Sp{$a}" => "class Sp{$a}\n{\n    public const X = V::V{$a};\n    public const Y = self::X;\n    protected const P = V::V{$a};\n    private const Q = V::V{$a};\n    public const PY = [self::Y, self::X];\n}\n",
                "Sc{$a}" => "final class Sc{$a} extends Sp{$a}\n{\n    public const X = V::V{$b};\n    public const Z = parent::Y;\n    public const W = self::Y;\n    public const R = self::P;\n    public const S = parent::X;\n    public const T = parent::Q;\n    public const U = self::PY;\n}\n",
            ], [['const', "Sc{$a}", 'Z'], ['const', "Sc{$a}", 'W'], ['const', "Sc{$a}", 'R'], ['const', "Sc{$a}", 'S'], ['const', "Sc{$a}", 'T'], ['const', "Sc{$a}", 'U'], ['const', "Sc{$a}", 'X'], ['const', "Sc{$a}", 'Y'], ['const', "Sp{$a}", 'Y']]);
            $this->program('p6', "Sk{$a}", [
                "Si{$a}" => "interface Si{$a}\n{\n    public const A = [self::B];\n    public const B = V::V{$a};\n}\n",
                "Sk{$a}" => "final class Sk{$a} implements Si{$a}\n{\n    public const B = V::V{$b};\n}\n",
            ], [['const', "Sk{$a}", 'A'], ['const', "Sk{$a}", 'B'], ['const', "Si{$a}", 'A']]);
            $this->program('p6', "Su{$a}", [
                "St{$a}" => "trait St{$a}\n{\n    public const int T = self::X + 1;\n    public const U = [self::X];\n}\n",
                "Sua{$a}" => "final class Sua{$a}\n{\n    use St{$a};\n\n    public const X = V::V{$a};\n}\n",
                "Sub{$a}" => "final class Sub{$a}\n{\n    use St{$a};\n\n    public const X = 1;\n}\n",
            ], [['const', "Sua{$a}", 'T'], ['const', "Sua{$a}", 'U'], ['const', "Sub{$a}", 'T'], ['const', "Sub{$a}", 'U']]);
        }
        foreach ([0, 1, 5, 12, 15, 17] as $a) {
            $this->program('p6', "Sv{$a}", [
                "Sv{$a}" => "class Sv{$a}\n{\n    protected const P = V::V{$a};\n    private const Q = V::V{$a};\n    public const R = self::Q;\n}\n",
                "Sw{$a}" => "final class Sw{$a} extends Sv{$a}\n{\n    public const A = self::P;\n    public const B = Sv{$a}::P;\n    public const C = parent::Q;\n}\n",
                "Sx{$a}" => "final class Sx{$a}\n{\n    public const A = Sv{$a}::P;\n    public const B = Sv{$a}::R;\n}\n",
                "Sy{$a}" => "class Sy{$a} extends Sv{$a}\n{\n    protected const P = 2;\n}\n",
                "Sz{$a}" => "final class Sz{$a} extends Sv{$a}\n{\n    public const A = Sy{$a}::P;\n}\n",
            ], [['const', "Sw{$a}", 'A'], ['const', "Sw{$a}", 'B'], ['const', "Sw{$a}", 'C'], ['const', "Sx{$a}", 'A'], ['const', "Sx{$a}", 'B'], ['const', "Sv{$a}", 'R'], ['const', "Sz{$a}", 'A']]);
        }
        $this->program('p6', 'Cy', ['Cy' => "final class Cy\n{\n    public const A = self::B;\n    public const B = [self::A];\n    public const C = 1;\n}\n"], [['const', 'Cy', 'A'], ['const', 'Cy', 'C']]);
        $this->program('p6', 'Cya', [
            'Cya' => "final class Cya\n{\n    public const A = Cyb::A;\n}\n",
            'Cyb' => "final class Cyb\n{\n    public const A = Cya::A;\n    public const B = 1;\n}\n",
        ], [['const', 'Cya', 'A'], ['const', 'Cyb', 'B']]);
        // A trait constant through self, with two using classes; and a trait read directly.
        $this->program('p6', 'Tw', [
            'Twt' => "trait Twt\n{\n    public const C = self::X * 10;\n}\n",
            'Twa' => "final class Twa\n{\n    use Twt;\n\n    public const X = 1;\n}\n",
            'Twb' => "final class Twb\n{\n    use Twt;\n\n    public const X = 2;\n}\n",
            'Twr' => "final class Twr\n{\n    public const C = Twt::C;\n}\n",
        ], [['const', 'Twa', 'C'], ['const', 'Twb', 'C'], ['const', 'Twr', 'C']]);
    }

    /**
     * The compile-time shapes of section 0 of the design (and failing run-time ones), in each context of
     * a file next to the read class.
     */
    private function shapes(): void
    {
        $shapes = ['[[1] => 2]', '[V::V17 => 2]', '[...1]', '[...V::V1]', '[V::V17 => 1][0] ?? 2', '1 % 0', '[1][5]', "'a' . 1.5", 'V::V9 < \'a\'', '[1, 2]', "[...['x' => 1], ...[2]]", '[false && V::V17 => 1]'];
        $contexts = [
            'member' => "final class %1\$s\n{\n    public const A = 1;\n    public const S = %2\$s;\n}\n",
            'sibling' => "final class %1\$s\n{\n    public const A = 1;\n}\n\nfinal class %1\$sOther\n{\n    public const S = %2\$s;\n}\n",
            'body' => "final class %1\$s\n{\n    public const A = 1;\n\n    public static function m(): mixed\n    {\n        return %2\$s;\n    }\n}\n",
            'closure' => "final class %1\$s\n{\n    public const A = 1;\n\n    public static function m(): mixed\n    {\n        return static fn (): mixed => %2\$s;\n    }\n}\n",
            'attribute' => "final class %1\$s\n{\n    public const A = 1;\n\n    #[Attr(%2\$s)]\n    public static function m(): void\n    {\n    }\n}\n",
            'static' => "final class %1\$s\n{\n    public const A = 1;\n\n    public static function m(): mixed\n    {\n        static \$s = %2\$s;\n\n        return \$s;\n    }\n}\n",
            'parameter' => "final class %1\$s\n{\n    public const A = 1;\n\n    public static function m(mixed \$p = %2\$s): mixed\n    {\n        return \$p;\n    }\n}\n",
            'property' => "final class %1\$s\n{\n    public const A = 1;\n    public mixed \$p = %2\$s;\n}\n",
            'global' => "const G_%1\$s = %2\$s;\n\nfinal class %1\$s\n{\n    public const A = 1;\n}\n",
        ];
        $n = 0;
        foreach ($shapes as $shape) {
            foreach ($contexts as $context => $template) {
                $name = 'Sh' . $n++;
                $this->layout('p6', $name, [$name => [sprintf($template, $name, $shape), [$name, $name . 'Other']]], [['const', $name, 'A']]);
            }
        }
    }

    /**
     * The syntax pass of the file check (check 3) against PHP's compiler: every node class it accepts, and
     * every condition under which it refuses a node, in each context of a constant expression, next to the
     * read class. The binary operators, magic constants and casts are those of the installed php-parser,
     * so a node class it adds meets PHP's compiler here.
     */
    private function syntaxPass(): void
    {
        $n = 0;
        foreach ($this->syntaxForms() as [$key, $form, $arguments]) {
            foreach (self::SYNTAX_TEMPLATES as $context => $template) {
                if ($arguments && !in_array($context, ['attribute', 'class-attribute'], true)) {
                    continue;
                }
                $name = 'Syn' . $n++;
                $this->layout('p6', $name, [$name => [sprintf($template, $name, $form), [$name]]], [['const', $name, 'A', ['syntax' => [$key, $context]]]]);
            }
        }
    }

    /**
     * @return list<array{string, string, bool}> the production or the condition, the form, and whether the
     *         form is an argument list, which only an attribute holds
     */
    private function syntaxForms(): array
    {
        $forms = [
            [Scalar\Int_::class, '7'],
            [Scalar\Float_::class, '1.5'],
            [Scalar\String_::class, "'s'"],
            [Expr\ConstFetch::class, 'PHP_INT_MAX'],
            [Expr\ClassConstFetch::class, 'V::V1'],
            [Expr\PropertyFetch::class, 'E::A->name'],
            [Expr\NullsafePropertyFetch::class, 'E::A?->name'],
            [Expr\Array_::class, "[1, 'k' => 2, ...[3]]"],
            [Expr\ArrayDimFetch::class, '[1, 2][1]'],
            [Expr\UnaryMinus::class, '-7'],
            [Expr\UnaryPlus::class, '+7'],
            [Expr\BitwiseNot::class, '~7'],
            [Expr\BooleanNot::class, '!7'],
            [Expr\Ternary::class, '1 ? 2 : 3'],
            [Expr\Ternary::class, '0 ?: 2'],
            // PHP accepts nested ternaries without parentheses in a constant expression, as php-parser reads them.
            [Expr\Ternary::class, '1 ? 2 : 3 ? 4 : 5'],
            [Expr\New_::class, 'new Cls()'],
            [Expr\New_::class, 'new Cls(value: 1)'],
            [Expr\New_::class, 'new self()'],
            [Expr\New_::class, 'new parent()'],
            ['empty-dim', '[1, 2][]'],
            ['empty-dim', '[1, 2][] ?? 3'],
            ['empty-dim', '[1, 2][] === 1'],
            // PHP reads `\self::class` as `self::class`, but PHPStan finds no class of a file that writes `\self` or
            // `\parent`, so a read of such a class is refused before the file check (the unit test pins those names).
            ['self-class', 'self::class'],
            ['parent-class', 'parent::class'],
            ['parent-class', 'PARENT::class'],
            ['parent-constant', 'parent::A'],
            ['static', 'static::class'],
            ['static', 'static::A'],
            ['static', '\\static::A'],
            ['static', 'new static()'],
            ['prefixed-special', '\\self::A'],
            ['prefixed-special', 'namespace\\parent::A'],
            ['prefixed-special', 'new \\self()'],
            ['qualified-special', 'Sub\\self::A'],
            ['class-of-expression', 'E::A::class'],
            ['class-of-expression', 'V::class::V1'],
            ['computed-name', "V::{'V1'}"],
            ['computed-name', "E::A->{'name'}"],
            ['new-class', 'new class {}'],
            ['new-class', 'new (Cls::class)()'],
            ['argument-unpack', 'new Cls(...[1])'],
            ['argument-placeholder', 'new Cls(...)'],
            ['positional-after-named', 'new Cls(value: 1, 2)'],
            ['by-reference', '[&$x]'],
            ['from-8-5', 'static function () { return 1; }'],
            ['from-8-5', 'strlen(...)'],
            ['other', "strlen('a')"],
            ['other', '$x'],
            ['other', 'match (1) { default => 1 }'],
            ['other', '"a{$x}"'],
            ['other', 'static fn () => 1'],
            ['other', 'function () { return 1; }'],
            ['other', '@V::V1'],
            ['other', 'V::V1 instanceof Cls'],
            ['other', 'print 1'],
        ];
        foreach (self::nodeClasses('Expr/BinaryOp') as $class) {
            $forms[] = [$class, self::printed($class, [new Scalar\Int_(6), new Scalar\Int_(3)])];
        }
        foreach (self::nodeClasses('Scalar/MagicConst') as $class) {
            $forms[] = [$class, self::printed($class, [])];
        }
        foreach (self::nodeClasses('Expr/Cast') as $class) {
            $forms[] = ['from-8-5', self::printed($class, [new Scalar\Int_(1)])];
        }
        $forms = array_map(static fn (array $form): array => [$form[0], $form[1], false], $forms);
        foreach ([['argument-unpack', '...[1]'], ['positional-after-named', 'value: 1, 2'], ['duplicate-named', 'value: 1, value: 2'], ['named', 'value: 1']] as [$key, $arguments]) {
            $forms[] = [$key, $arguments, true];
        }

        return $forms;
    }

    /**
     * @param class-string<Node> $class
     * @param list<Node> $arguments
     */
    private static function printed(string $class, array $arguments): string
    {
        $node = (new ReflectionClass($class))->newInstance(...$arguments);
        if (!$node instanceof Expr) {
            throw new RuntimeException(sprintf('%s is not an expression.', $class));
        }

        return (new Standard())->prettyPrintExpr($node);
    }

    /**
     * The concrete node classes that a directory of the installed php-parser declares, without the aliases
     * it keeps for old names.
     *
     * @return list<class-string<Node>>
     */
    public static function nodeClasses(string $directory): array
    {
        $root = dirname((string) (new ReflectionClass(Node::class))->getFileName()) . '/Node/';
        $classes = [];
        foreach (glob($root . $directory . '/*.php') ?: [] as $file) {
            $class = 'PhpParser\\Node\\' . str_replace('/', '\\', $directory) . '\\' . basename($file, '.php');
            if (!is_a($class, Node::class, true)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || $reflection->getName() !== $class) {
                continue;
            }
            $classes[] = $class;
        }
        sort($classes);

        return $classes;
    }

    /**
     * One top-level statement of each kind next to the read class, and the accepted ones.
     */
    private function topLevel(): void
    {
        $statements = [
            "throw new \\RuntimeException('top');",
            'return;',
            "\\define('Dc\\\\TL_D', 1);",
            'if (true) {
}',
            "echo '';",
            'declare(ticks=1);',
            'const TL_G = 1;',
            'const TL_H = Cls::class;',
            'function tlHelper(): int
{
    return 1;
}',
            'use Dc\\Cls as ClsAlias;',
            // After the namespace of the header: no longer a statement that opens the file.
            'declare(strict_types=1);',
        ];
        foreach ($statements as $n => $statement) {
            $name = 'Tl_' . $n;
            $parent = $n === 1 ? ' extends Open' : '';
            $this->layout('p6', $name, [$name => [$statement . "\n\nfinal class {$name}{$parent}\n{\n    public const A = 1;\n}\n", [$name]]], [['const', $name, 'A']]);
        }
        // declare(strict_types) where PHP's compiler accepts it and where it stops the whole file, and other
        // directives, which the file check refuses wherever they are.
        $declares = [
            "<?php\n\ndeclare(strict_types=0);\n\nnamespace Dc;\n\n",
            "<?php\n\ndeclare(strict_types=1);\ndeclare(strict_types=1);\n\nnamespace Dc;\n\n",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Dc {\n\n",
            "<?php\n\ndeclare(strict_types=2);\n\nnamespace Dc;\n\n",
            "<?php\n\ndeclare(strict_types=true);\n\nnamespace Dc;\n\n",
            "<?php\n\ndeclare(strict_types=1 - 0);\n\nnamespace Dc;\n\n",
            "<?php\n\nnamespace Dc {\n\ndeclare(strict_types=1);\n\n",
            "\u{FEFF}<?php\n\ndeclare(strict_types=1);\n\nnamespace Dc;\n\n",
        ];
        foreach ($declares as $n => $header) {
            $name = 'Tld' . $n;
            $close = str_contains($header, 'namespace Dc {') ? "}\n" : '';
            $this->files['lazy/' . $name . '.php'] = $header . "final class {$name}\n{\n    public const A = 1;\n}\n" . $close;
            $this->classes[self::NAMESPACE . '\\' . $name] = 'lazy/' . $name . '.php';
            $this->entry('p6', $name . '-0', 'const', self::NAMESPACE . '\\' . $name, 'A', ['preload' => [self::NAMESPACE . '\\' . $name], 'program' => $name]);
        }
        foreach (['declare(strict_types=1);', 'declare(ticks=1);', 'declare(ticks=PHP_INT_MAX);'] as $n => $statement) {
            $name = 'Tlb' . $n;
            $this->layout('p6', $name, [$name => ["final class {$name}\n{\n    public const A = 1;\n\n    public static function m(): void\n    {\n        {$statement}\n    }\n}\n", [$name]]], [['const', $name, 'A']]);
        }
        // A global constant that reads a class whose own file fails when it is included.
        $this->layout('p6', 'Tlg', [
            'Tlg' => ["const TLG = Tlv::A;\n\nfinal class Tlg\n{\n    public const A = 1;\n}\n", ['Tlg']],
            'Tlv' => ["const TLV = 1 % 0;\n\nfinal class Tlv\n{\n    public const A = 1;\n}\n", ['Tlv']],
        ], [['const', 'Tlg', 'A']]);
    }

    /**
     * Class linking: each condition of check 10 failing and passing, the trait composition of check 8 and
     * the inherited constants of check 9. Rows where PHP rejects the declaration are flagged `link`.
     */
    private function linking(): void
    {
        $rows = [
            'L1' => [['Lb1' => "class Lb1\n{\n}\n", 'L1' => "final class L1\n{\n    use Lb1;\n\n    public const A = 1;\n}\n"], true],
            'L2' => [['Lt2a' => "trait Lt2a\n{\n    public function m(): int\n    {\n        return 1;\n    }\n}\n", 'Lt2b' => "trait Lt2b\n{\n    public function m(): int\n    {\n        return 2;\n    }\n}\n", 'L2' => "final class L2\n{\n    use Lt2a, Lt2b {\n        Lt2a::m insteadof Lt2b;\n    }\n\n    public const A = 1;\n}\n"], false],
            'L3' => [['Lt3a' => "trait Lt3a\n{\n    public function m(): int\n    {\n        return 1;\n    }\n}\n", 'Lt3b' => "trait Lt3b\n{\n    public function m(): int\n    {\n        return 2;\n    }\n}\n", 'L3' => "final class L3\n{\n    use Lt3a, Lt3b;\n\n    public const A = 1;\n}\n"], true],
            'L4' => [['Lt4' => "trait Lt4\n{\n    public function m(): int\n    {\n        return 1;\n    }\n}\n", 'Lt4a' => "trait Lt4a\n{\n    use Lt4;\n}\n", 'Lt4b' => "trait Lt4b\n{\n    use Lt4;\n}\n", 'L4' => "final class L4\n{\n    use Lt4a, Lt4b;\n\n    public const A = 1;\n}\n"], false],
            'L5' => [['Lb5' => "class Lb5\n{\n    public function m(int \$x): int\n    {\n        return \$x;\n    }\n}\n", 'Lt5' => "trait Lt5\n{\n    abstract public function m(string \$x): int;\n}\n", 'L5' => "final class L5 extends Lb5\n{\n    use Lt5;\n\n    public const A = 1;\n}\n"], false],
            'L6' => [['Lt6' => "trait Lt6\n{\n    public \$p = 1;\n}\n", 'L6' => "enum L6\n{\n    use Lt6;\n\n    case X;\n    public const A = 1;\n}\n"], true],
            'L6b' => [['Lt6b' => "trait Lt6b\n{\n    public readonly string \$name;\n}\n", 'L6b' => "enum L6b\n{\n    use Lt6b;\n\n    case X;\n    public const A = 1;\n}\n"], false],
            'L7' => [['Lt7' => "trait Lt7\n{\n    public function __toString(): string\n    {\n        return '';\n    }\n}\n", 'L7' => "enum L7\n{\n    use Lt7;\n\n    case X;\n    public const A = 1;\n}\n"], true],
            'L7b' => [['Lt7b' => "trait Lt7b\n{\n    public function __call(string \$name, array \$arguments): mixed\n    {\n        return 1;\n    }\n}\n", 'L7b' => "enum L7b\n{\n    use Lt7b;\n\n    case X;\n    public const A = 1;\n}\n"], false],
            'L7c' => [['Lt7c' => "trait Lt7c\n{\n    public function __helper(): int\n    {\n        return 1;\n    }\n}\n", 'L7c' => "enum L7c\n{\n    use Lt7c;\n\n    case X;\n    public const A = 1;\n}\n"], false],
            'L8' => [['Lt8' => "trait Lt8\n{\n    public int \$p = 1;\n}\n", 'L8' => "final readonly class L8\n{\n    use Lt8;\n\n    public const A = 1;\n}\n"], true],
            'L9' => [['Li9' => "interface Li9\n{\n}\n", 'L9' => "final class L9 implements Li9, Li9\n{\n    public const A = 1;\n}\n"], true],
            'L10' => [['L10' => "enum L10 implements \\UnitEnum\n{\n    case X;\n    public const A = 1;\n}\n"], true],
            'L11' => [['L11' => "abstract class L11 implements \\SessionHandlerInterface\n{\n    public const A = 1;\n}\n"], false],
            'L12' => [['L12' => "abstract class L12 implements \\UnitEnum\n{\n    public const A = 1;\n}\n"], true],
            'L13' => [['L13' => "final class L13 implements \\Traversable\n{\n    public const A = 1;\n}\n"], true],
            'L13b' => [['L13b' => "abstract class L13b implements \\Traversable\n{\n    public const A = 1;\n}\n"], false],
            'L14' => [['L14' => "abstract class L14 implements \\Throwable\n{\n    public const A = 1;\n}\n"], true],
            'L14b' => [['L14b' => "abstract class L14b extends \\RuntimeException implements \\Throwable\n{\n    public const A = 1;\n}\n"], false],
            'L15' => [['Lb15' => "class Lb15\n{\n    public int \$p {\n        get => 1;\n    }\n}\n", 'L15' => "final class L15 extends Lb15\n{\n    public const A = 1;\n}\n"], false],
            'L16' => [['L16' => "final class L16\n{\n    public const A = 1;\n    public private(set) int \$p = 1;\n}\n"], false],
            'L17' => [['Lb17' => "class Lb17\n{\n    public const X = 1;\n}\n", 'Li17' => "interface Li17\n{\n    public const X = 2;\n}\n", 'L17' => "final class L17 extends Lb17 implements Li17\n{\n    public const A = 1;\n}\n"], false],
            'L18' => [['Lt18' => "trait Lt18\n{\n    public const X = 1;\n}\n", 'L18' => "final class L18\n{\n    use Lt18;\n\n    public const X = 1;\n    public const A = 1;\n}\n"], false],
            'L18b' => [['Lt18b' => "trait Lt18b\n{\n    public const X = 1;\n}\n", 'L18b' => "final class L18b\n{\n    use Lt18b;\n\n    public const X = 2;\n    public const A = 1;\n}\n"], false],
            'L19' => [['Lb19' => "class Lb19\n{\n    public function m(): int\n    {\n        return 1;\n    }\n}\n", 'Li19' => "interface Li19\n{\n    public function m(): int;\n}\n", 'L19' => "final class L19 extends Lb19 implements Li19\n{\n    public const A = 1;\n}\n"], false],
            'L20' => [['Li20a' => "interface Li20a\n{\n    public function m(): int;\n}\n", 'Li20b' => "interface Li20b\n{\n    public function m(): int;\n}\n", 'L20' => "abstract class L20 implements Li20a, Li20b\n{\n    public const A = 1;\n}\n"], false],
            'L21' => [['Li21' => "interface Li21\n{\n    public static function cases(): array;\n}\n", 'L21' => "enum L21 implements Li21\n{\n    case X;\n    public const A = 1;\n}\n"], false],
            'L22' => [['Li22' => "interface Li22\n{\n    public function m(): int;\n}\n", 'Li22a' => "interface Li22a extends Li22\n{\n}\n", 'Li22b' => "interface Li22b extends Li22\n{\n}\n", 'L22' => "abstract class L22 implements Li22a, Li22b\n{\n    public const A = 1;\n}\n"], false],
            'L23' => [['Lt23' => "trait Lt23\n{\n    public function m(): int\n    {\n        return 1;\n    }\n}\n", 'L23' => "final class L23\n{\n    use Lt23;\n\n    public const A = 1;\n}\n"], false],
            'L24' => [['L24' => "final class L24 extends \\DateTimeImmutable\n{\n    public const A = 1;\n}\n"], false],
            'L25' => [['Li25' => "interface Li25 extends \\Throwable\n{\n}\n", 'L25' => "final class L25 extends \\RuntimeException implements Li25\n{\n    public const A = 1;\n}\n"], false],
        ];
        foreach ($rows as $name => [$classLikes, $link]) {
            $flag = $link ? ['link' => true] : [];
            $this->program('p6', $name, $classLikes + [$name . 'Reader' => "final class {$name}Reader\n{\n    public const A = {$name}::A;\n}\n"], [
                ['const', $name, 'A', $flag],
                ['const', $name . 'Reader', 'A', $flag],
            ]);
        }
    }

    /**
     * Declaration order inside a file and across files, and unresolvable needs.
     */
    private function declarationOrder(): void
    {
        $this->layout('p6', 'Do1', ['Do1' => ["final class Do1\n{\n    public const A = 1;\n}\n\nfinal class Do1Child extends Do1Middle\n{\n}\n\nclass Do1Middle extends Open\n{\n}\n", ['Do1', 'Do1Child', 'Do1Middle']]], [['const', 'Do1', 'A']]);
        $this->layout('p6', 'Do2', ['Do2' => ["final class Do2\n{\n    public const A = 1;\n}\n\nfinal class Do2Impl implements Do2Iface\n{\n}\n\ninterface Do2Iface extends Iface\n{\n}\n", ['Do2', 'Do2Impl', 'Do2Iface']]], [['const', 'Do2', 'A']]);
        $this->layout('p6', 'Do3', ['Do3' => ["final class Do3\n{\n    public const A = 1;\n}\n\nfinal class Do3Child extends Do3Root\n{\n}\n\nclass Do3Root\n{\n}\n", ['Do3', 'Do3Child', 'Do3Root']]], [['const', 'Do3', 'A']]);
        $this->layout('p6', 'Do4', ['Do4' => ["final class Do4\n{\n    public const A = 1;\n}\n\nclass Do4Child extends Do4Parent\n{\n}\n\nfunction declareDo4Parent(): void\n{\n    class Do4Parent\n    {\n    }\n}\n", ['Do4', 'Do4Child']]], [['const', 'Do4', 'A']]);
        $this->layout('p6', 'Do11', [
            'Do11' => ["final class Do11\n{\n    public const A = 1;\n}\n\nclass Do11Child extends Do11Parent\n{\n}\n", ['Do11', 'Do11Child']],
            'Do11p' => ["function declareDo11Parent(): void\n{\n    class Do11Parent\n    {\n    }\n}\n", ['Do11Parent']],
        ], [['const', 'Do11', 'A']]);
        $this->layout('p6', 'Do5', [
            'Do5' => ["class Do5 extends Do5p\n{\n    public const A = 1;\n}\n", ['Do5']],
            'Do5p' => ["class Do5p\n{\n    public const X = 1;\n}\n\nfinal class Do5q extends Do5\n{\n}\n", ['Do5p', 'Do5q']],
        ], [['const', 'Do5', 'A'], ['const', 'Do5p', 'X']]);
        $this->layout('p6', 'Do6', ['Do6' => ["final class Do6\n{\n    public const A = 1;\n}\n\nclass Do6Broken extends MissingParent\n{\n    use MissingTrait;\n}\n", ['Do6', 'Do6Broken']]], [['const', 'Do6', 'A']]);
        $this->layout('p6', 'Do7', ['Do7' => ["const DO7 = Do7::A;\n\nfinal class Do7 extends Open\n{\n    public const A = 1;\n}\n", ['Do7']]], [['const', 'Do7', 'A']]);
        $this->layout('p6', 'Do8', ['Do8' => ["final class Do8\n{\n    public const A = 1;\n}\n\nclass Do8Child extends Do8Base\n{\n}\n\nclass Do8Base\n{\n}\n", ['Do8', 'Do8Child', 'Do8Base']]], [['const', 'Do8', 'A']]);
        $this->layout('p6', 'Do9', ['Do9' => ["class Do9Base\n{\n}\n\nfinal class Do9 extends Do9Base\n{\n    public const A = 1;\n}\n", ['Do9', 'Do9Base']]], [['const', 'Do9', 'A']]);
        $this->layout('p6', 'Do10', ['Do10' => ["if (true) {\n    final class Do10\n    {\n        public const A = 1;\n    }\n} else {\n    final class Do10\n    {\n        public const A = 2;\n    }\n}\n", ['Do10']]], [['const', 'Do10', 'A']]);
    }

    /**
     * `new` with constants and property defaults in the class, an abstract parent, an interface and a trait.
     */
    private function instantiation(): void
    {
        foreach (array_keys(self::POOL) as $a) {
            $this->program('p6', "Nc{$a}", [
                "Nb{$a}" => "abstract class Nb{$a}\n{\n    public const int B = 1;\n    public \$q = V::V{$a};\n}\n",
                "Ni{$a}" => "interface Ni{$a}\n{\n    public const I = V::V{$a};\n}\n",
                "Nt{$a}" => "trait Nt{$a}\n{\n    public ?int \$t = 1;\n    public \$u = [V::V{$a}];\n}\n",
                "Nc{$a}" => "final class Nc{$a} extends Nb{$a} implements Ni{$a}\n{\n    use Nt{$a};\n\n    public const C = V::V{$a};\n    public int|string \$p = V::V{$a};\n    public static \$s = [V::V{$a}];\n}\n",
            ], [['new', "Nc{$a}", '', ['props' => ['p', 'q', 't', 'u']]], ['const', "Nc{$a}", 'C'], ['const', "Nc{$a}", 'B'], ['const', "Nc{$a}", 'I']]);
        }
    }

    /**
     * The rules that only a whole program reaches: names PHP cannot resolve, `::class`, calls, casts,
     * magic constants, built-in classes, global and shadowed constants, declarations found twice.
     */
    private function programRules(): void
    {
        $initializers = [
            'Missing::X', 'V::MISSING', 'Cls::class', "strlen('a')", "(int) '1'", '__LINE__', '\\DateTimeInterface::ATOM', 'GC', '\\Dc\\GC', 'M_SQRT3', '\\M_SQRT3',
            'static::A', 'Iface::X', 'E::C', 'E::A->value', 'Eb::A?->value', '[...E::A]', '[E::A => 1]', 'V::V9 ? 1 : 2', 'V::V1 ?: 2', 'V::V16 ?: 2', 'V::V0 ? V::V17 : V::V18',
        ];
        foreach ($initializers as $n => $initializer) {
            $name = 'Pr' . $n;
            $this->program('p6', $name, [$name => "final class {$name}\n{\n    public const A = 1;\n    public const B = {$initializer};\n}\n"], [['const', $name, 'B'], ['const', $name, 'A']]);
        }
        $this->qualifiedBuiltins();
        $this->importsInUse();
        $this->declaredNames();
        $this->droppedBranches();
        $this->layout('p6', 'Twice', ['Twice' => ["final class Twice\n{\n    public const A = 1;\n}\n\nfinal class Twice\n{\n    public const A = 2;\n}\n", ['Twice']]], [['const', 'Twice', 'A']]);
    }

    /**
     * Names ending in a built-in name in the other places an initializer is evaluated: a global constant
     * that runs when PHP includes the file, a backed enum's case, and a file that declares such constants
     * in its own namespace (PHP reads those values: 5, 3.0, 1.0, 7), with an import of a built-in under
     * another name as the accepted control.
     */
    private function qualifiedBuiltins(): void
    {
        $this->layout('p6', 'Qg', ['Qg' => ["const QG = \\Nope\\PHP_INT_MAX;\n\nfinal class Qg\n{\n    public const A = 1;\n}\n", ['Qg']]], [['const', 'Qg', 'A']]);
        $this->layout('p6', 'Qh', ['Qh' => ["use const Dc\\Sub\\INF;\n\nconst QH = INF;\n\nfinal class Qh\n{\n    public const A = 1;\n}\n", ['Qh']]], [['const', 'Qh', 'A']]);
        // The same for a constant modelled per platform: an import of another namespace's constant is that
        // constant, and an import of the global one under another name is the global one.
        $this->layout('p6', 'Qo', ['Qo' => ["use const Dc\\Other\\PHP_EOL;\n\nconst QO = PHP_EOL;\n\nfinal class Qo\n{\n    public const A = 1;\n}\n", ['Qo']]], [['const', 'Qo', 'A']]);
        $this->layout('p6', 'Qeol', ['Qeol' => ["use const PHP_EOL as EOL;\n\nfinal class Qeol\n{\n    public const A = 1;\n    public const B = EOL;\n}\n", ['Qeol']]], [['const', 'Qeol', 'A'], ['const', 'Qeol', 'B']]);
        // A global constant modelled per platform, which PHP evaluates when it includes the file.
        $this->layout('p6', 'Qpg', ['Qpg' => ["const QPG = DIRECTORY_SEPARATOR . 'tmp';\n\nfinal class Qpg\n{\n    public const A = 1;\n    public const B = QPG;\n}\n", ['Qpg']]], [['const', 'Qpg', 'A'], ['const', 'Qpg', 'B']]);
        $this->program('p6', 'Qe', ['Qe' => "enum Qe: int\n{\n    case A = \\Nope\\PHP_INT_MAX;\n    case B = 1;\n}\n"], [['from', 'Qe', 'tryFrom', ['arg' => 1]], ['value', 'Qe', 'B'], ['const', 'Qe', 'B']]);
        $this->program('p6', 'Qf', ['Qf' => "enum Qf: int\n{\n    case A = 1;\n    case B = Sub\\PHP_INT_MAX;\n}\n"], [['from', 'Qf', 'tryFrom', ['arg' => 5]], ['value', 'Qf', 'A']]);
        $this->layout('p6', 'Qd', ['Qd' => [
            "namespace Dc\\Qds;\n\nconst PHP_INT_MAX = 5;\nconst M_PI = 3.0;\nconst INF = 1.0;\nconst PHP_INT_MIN = 7;\n\n"
            . "namespace Dc;\n\nuse const Dc\\Qds\\PHP_INT_MIN;\nuse const PHP_INT_MAX as BIG;\n\n"
            . "final class Qd\n{\n    public const A = 1;\n    public const X = Qds\\PHP_INT_MAX;\n    public const Y = \\Dc\\Qds\\M_PI;\n    public const Z = namespace\\Qds\\INF;\n"
            . "    public const U = PHP_INT_MIN;\n    public const W = BIG;\n    public const T = [Qds\\PHP_INT_MAX, \\PHP_INT_MAX];\n}\n",
            ['Qd'],
        ]], [['const', 'Qd', 'A'], ['const', 'Qd', 'X'], ['const', 'Qd', 'Y'], ['const', 'Qd', 'Z'], ['const', 'Qd', 'U'], ['const', 'Qd', 'W'], ['const', 'Qd', 'T']]);
        // The file check refuses a file with a case value it cannot evaluate, so the enum has a file of its own.
        $this->layout('p6', 'Qde', ['Qde' => [
            "namespace Dc\\Qes;\n\nconst PHP_INT_MAX = 5;\n\nnamespace Dc;\n\nenum Qde: int\n{\n    case A = Qes\\PHP_INT_MAX;\n    case B = 1;\n}\n",
            ['Qde'],
        ]], [['from', 'Qde', 'tryFrom', ['arg' => 5]], ['value', 'Qde', 'A'], ['const', 'Qde', 'B']]);
    }

    /**
     * Check 11: imports of a name the file declares, before and after the declaration, in each kind and
     * case; imports under a reserved name; an import in another namespace block; and accepted imports.
     */
    private function importsInUse(): void
    {
        $files = [
            "use Dc\\Other\\Iu0;\n\n%s",
            "%s\nuse Dc\\Other\\Iu1;\n",
            "use function Dc\\Other\\iu2f;\n\nfunction iu2f(): int\n{\n    return 1;\n}\n\n%s",
            "function iu3f(): int\n{\n    return 1;\n}\n\nuse function Dc\\Other\\IU3F;\n\n%s",
            "use const Dc\\Other\\IU4;\n\nconst IU4 = 1;\n\n%s",
            "const IU5 = 1;\n\nuse const Dc\\Other\\IU5;\n\n%s",
            "use const Dc\\IU6;\n\nconst IU6 = 1;\n\n%s",
            "use const Dc\\Other\\iu7;\n\nconst IU7 = 1;\n\n%s",
            "use Dc\\Cls as int;\n\n%s",
            "use const Dc\\GC as null;\n\n%s",
            "function iu10f(): void\n{\n    final class Iu10Inner\n    {\n    }\n}\n\nuse Dc\\Other\\Iu10Inner;\n\n%s",
            "use Dc\\Other\\Iu11b;\n\nnamespace Dc;\n\nfinal class Iu11b\n{\n}\n\n%s",
            "use Dc\\Cls;\nuse function strlen;\nuse const PHP_INT_MAX as BIG2;\nuse Dc\\{V, E};\n\n%s",
        ];
        foreach ($files as $n => $template) {
            $name = 'Iu' . $n;
            $class = "final class {$name}\n{\n    public const A = 1;\n}\n";
            $this->layout('p6', $name, [$name => [sprintf($template, $class), [$name]]], [['const', $name, 'A']]);
        }
    }

    /**
     * Check 12: a file that declares, next to the read class, a name PHP already has when it includes the
     * file: a class-like, a function or a global constant built into PHP (in another case for a class-like),
     * one an extension of PHP may have, or one declared earlier in the same file (a constant in a namespace
     * block that differs only in case, two in one statement), `null`, and a class-like named like a reserved
     * type; with names PHP accepts as the
     * control: built-in names in a namespace, constants that differ in the case of their own name, a function
     * declared inside another one. The file is written with namespace blocks, so that it has a global one.
     */
    private function declaredNames(): void
    {
        $rows = [
            "namespace {\n\nfinal class Directory\n{\n}\n\n}\n",
            "namespace {\n\ninterface splobserver\n{\n}\n\n}\n",
            "namespace {\n\nenum php_user_filter\n{\n}\n\n}\n",
            "namespace {\n\nfunction str_rot13(string \$s): string\n{\n    return \$s;\n}\n\n}\n",
            "namespace {\n\nconst SORT_NATURAL = 0;\n\n}\n",
            "namespace {\n\nconst __COMPILER_HALT_OFFSET__ = 1;\n\n}\n",
            "namespace Dc {\n\nconst DN6 = 1;\nconst DN6 = 2;\n\n}\n",
            "namespace Dc {\n\nconst DN7 = 1;\n\n}\n\nnamespace dc {\n\nconst DN7 = 2;\n\n}\n",
            "namespace Dc {\n\nconst DN8 = 1, DN8 = 2;\n\n}\n",
            "namespace Dc {\n\nfinal class Dn9Other\n{\n}\n\ninterface dn9other\n{\n}\n\n}\n",
            "namespace Dc {\n\nfunction dn10f(): int\n{\n    return 1;\n}\n\nfunction DN10F(): int\n{\n    return 2;\n}\n\n}\n",
            "namespace Dc {\n\nconst NULL = 1;\n\n}\n",
            "namespace Dc\\Dn12 {\n\nfinal class Directory\n{\n}\n\nfunction str_rot13(string \$s): string\n{\n    return \$s;\n}\n\nconst SORT_NATURAL = 0;\nconst __COMPILER_HALT_OFFSET__ = 1;\nconst DN12 = 1;\nconst dn12 = 2;\n\n}\n\nnamespace Dc\\Dn12\\Sub {\n\nconst DN12 = 3;\n\n}\n",
            "namespace {\n\nfinal class Collator\n{\n}\n\n}\n",
            "namespace Dc {\n\nfunction dn14f(): void\n{\n    function dn14g(): void\n    {\n    }\n}\n\nfunction dn14g(): void\n{\n}\n\n}\n",
            "namespace Dc {\n\ntrait VOID\n{\n}\n\n}\n",
        ];
        foreach ($rows as $n => $declarations) {
            $name = 'Dn' . $n;
            $relative = 'lazy/' . $name . '.php';
            $this->files[$relative] = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Dc {\n\nfinal class {$name}\n{\n    public const A = 1;\n}\n\n}\n\n" . $declarations;
            $this->classes[self::NAMESPACE . '\\' . $name] = $relative;
            $this->entry('p6', $name . '-0', 'const', self::NAMESPACE . '\\' . $name, 'A', ['preload' => [self::NAMESPACE . '\\' . $name], 'program' => $name]);
        }
    }

    /**
     * Constructs PHP rejects in a constant expression, in a branch that PHP drops while it compiles when
     * it computes the condition: PHP includes the file, and the file check refuses it as an
     * over-approximation; with && and ||, which keep both sides, PHP stops the file.
     */
    private function droppedBranches(): void
    {
        $forms = ['1 ?: parent::class', 'true ? 1 : [1][]', '1 ?? parent::class', 'false ? parent::class : 1', 'true ? 1 : static::A', 'true ? 1 : (int) 1.5', 'false && parent::class', 'true || [1][]'];
        foreach ($forms as $n => $form) {
            $name = 'Db' . $n;
            $this->layout('p6', $name, [$name => [sprintf(self::SYNTAX_TEMPLATES['member'], $name, $form), [$name]]], [['const', $name, 'A'], ['const', $name, 'S']]);
        }
    }

    // ----- P7 -----

    /**
     * Random programs: up to four class-likes (a class, a child, an interface, a backed enum) whose
     * constants are expressions of depth up to four over every production, read through a random access.
     */
    private function random(): void
    {
        mt_srand($this->seed + 7);
        for ($p = 0; $p < $this->randomPrograms; $p++) {
            $prefix = 'Rp' . $p;
            $classLikes = [];
            $reads = [];
            $refs = ['V::V' . mt_rand(0, 19), 'V::V' . mt_rand(0, 19), 'E::A', 'Eb::A', 'R::C' . mt_rand(0, 15)];
            $withInterface = mt_rand(0, 2) === 0;
            $withChild = mt_rand(0, 1) === 0;
            $withEnum = mt_rand(0, 2) === 0;
            if ($withInterface) {
                $constants = $this->randomConstants('I', $refs, 'self', 2);
                $classLikes[$prefix . 'I'] = "interface {$prefix}I\n{\n" . $constants[0] . "}\n";
                foreach ($constants[1] as $name) {
                    $reads[] = ['const', $prefix . 'I', $name];
                }
                $refs[] = $prefix . 'I::' . $constants[1][0];
            }
            $implements = $withInterface ? ' implements ' . $prefix . 'I' : '';
            $constants = $this->randomConstants('K', $refs, 'self', 3);
            $classLikes[$prefix . 'K'] = ($withChild ? 'class' : 'final class') . " {$prefix}K{$implements}\n{\n" . $constants[0] . "}\n";
            foreach ($constants[1] as $name) {
                $reads[] = ['const', $prefix . 'K', $name];
            }
            $refs[] = $prefix . 'K::' . $constants[1][mt_rand(0, count($constants[1]) - 1)];
            if ($withChild) {
                $constants = $this->randomConstants('C', [...$refs, 'parent::K0', 'self::K1'], 'self', 2);
                $classLikes[$prefix . 'C'] = "final class {$prefix}C extends {$prefix}K\n{\n" . $constants[0] . "}\n";
                foreach ($constants[1] as $name) {
                    $reads[] = ['const', $prefix . 'C', $name];
                }
                $reads[] = ['const', $prefix . 'C', 'K0'];
                $reads[] = ['new', $prefix . 'C', '', ['props' => []]];
            }
            if ($withEnum) {
                $constants = $this->randomConstants('N', $refs, 'self', 1);
                $case = mt_rand(0, 3) === 0 ? $this->randomExpression(2, $refs) : (string) mt_rand(0, 3);
                $classLikes[$prefix . 'N'] = "enum {$prefix}N: int\n{\n    case A = 1;\n    case B = {$case};\n" . $constants[0] . "}\n";
                $reads[] = ['from', $prefix . 'N', 'tryFrom', ['arg' => mt_rand(0, 3)]];
                $reads[] = ['value', $prefix . 'N', 'B'];
                $reads[] = ['const', $prefix . 'N', $constants[1][0]];
            }
            $this->program('p7', $prefix, $classLikes, $reads);
        }
    }

    /**
     * @param list<string> $refs
     * @return array{string, list<string>} the declarations, and the names declared
     */
    private function randomConstants(string $prefix, array $refs, string $self, int $count): array
    {
        $code = '';
        $names = [];
        for ($i = 0; $i < $count; $i++) {
            $name = $prefix . $i;
            $own = $names === [] ? [] : [$self . '::' . $names[mt_rand(0, count($names) - 1)]];
            // A reference to a constant declared after this one, in the same class-like.
            if ($i + 1 < $count && mt_rand(0, 3) === 0) {
                $own[] = $self . '::' . $prefix . ($i + 1);
            }
            $code .= sprintf("    public const %s = %s;\n", $name, $this->randomExpression(mt_rand(1, 4), [...$refs, ...$own]));
            $names[] = $name;
        }

        return [$code, $names];
    }

    /**
     * @param list<string> $refs
     */
    private function randomExpression(int $depth, array $refs): string
    {
        $leaf = function () use ($refs): string {
            return match (mt_rand(0, 5)) {
                0, 1 => $refs[mt_rand(0, count($refs) - 1)],
                2 => (string) mt_rand(-3, 9),
                3 => ["'a'", "'1'", "''", "'xy'"][mt_rand(0, 3)],
                4 => self::POOL[mt_rand(0, count(self::POOL) - 1)],
                default => ['true', 'false', 'null', '2.5', 'PHP_INT_MAX', '\\PHP_INT_MIN', 'Sub\\PHP_INT_MAX', 'namespace\\INF'][mt_rand(0, 7)],
            };
        };
        if ($depth <= 0) {
            return $leaf();
        }
        $sub = fn (): string => $this->randomExpression($depth - 1 - mt_rand(0, 1), $refs);

        return match (mt_rand(0, 11)) {
            0 => $leaf(),
            1, 2, 3 => '(' . $sub() . ' ' . self::BINARY[mt_rand(0, count(self::BINARY) - 1)] . ' ' . $sub() . ')',
            4 => ['-', '+', '~', '!'][mt_rand(0, 3)] . '(' . $sub() . ')',
            5 => '(' . $sub() . ' ? ' . $sub() . ' : ' . $sub() . ')',
            6 => '(' . $sub() . ' ?: ' . $sub() . ')',
            7 => '(' . $sub() . ' ?? ' . $sub() . ')',
            8 => $this->randomArray($depth, $refs),
            9 => $this->randomArray($depth, $refs) . '[' . ['0', '1', "'a'", '-1', 'true'][mt_rand(0, 4)] . ']',
            10 => '(' . $this->randomArray($depth, $refs) . '[' . $sub() . '] ?? ' . $sub() . ')',
            default => ['E::A->name', 'Eb::A->value', 'Eb::A', 'E::B'][mt_rand(0, 3)],
        };
    }

    /**
     * @param list<string> $refs
     */
    private function randomArray(int $depth, array $refs): string
    {
        $items = [];
        $length = mt_rand(0, 3);
        for ($i = 0; $i < $length; $i++) {
            $value = $this->randomExpression($depth - 2, $refs);
            $items[] = match (mt_rand(0, 4)) {
                0 => ['-3', '0', '1', "'k'", "'1'", 'true', 'PHP_INT_MAX'][mt_rand(0, 6)] . ' => ' . $value,
                1 => '...[' . $value . ']',
                default => $value,
            };
        }

        return '[' . implode(', ', $items) . ']';
    }

    // ----- P8 -----

    /**
     * The class files of the rule fixtures: every constant of each class-like they declare (a trait's are
     * read through no class, so not at all), and `tryFrom()` of each backed enum.
     */
    private function fixtures(string $directory): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        foreach (glob($directory . '/*.php') ?: [] as $path) {
            $code = (string) file_get_contents($path);
            $code = str_replace('namespace PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation;', 'namespace ' . self::NAMESPACE . '\\Fx;', $code);
            $relative = 'fx/' . basename($path);
            $this->files[$relative] = $code;
            /** @var list<Stmt\ClassLike> $classLikes */
            // The names are read with the malformed escapes removed, so that the corpus is the same whether the
            // parser rejects them or not; the file keeps them.
            $classLikes = $finder->findInstanceOf($parser->parse(MalformedUnicodeEscape::neutralised($code)) ?? [], Stmt\ClassLike::class);
            foreach ($classLikes as $classLike) {
                if ($classLike->name === null) {
                    continue;
                }
                $class = self::NAMESPACE . '\\Fx\\' . $classLike->name->toString();
                $this->classes[$class] ??= $relative;
                if ($classLike instanceof Stmt\Trait_) {
                    continue;
                }
                $id = 'fx-' . $classLike->name->toString();
                foreach ($classLike->stmts as $statement) {
                    // The translator checks visibility before it asks for a value; the oracle reads from outside.
                    $names = match (true) {
                        $statement instanceof Stmt\ClassConst && $statement->isPublic() => array_map(static fn ($const): string => $const->name->toString(), $statement->consts),
                        $statement instanceof Stmt\EnumCase => [$statement->name->toString()],
                        default => [],
                    };
                    foreach ($names as $name) {
                        $this->entry('p8', $id . '-' . $name, 'const', $class, $name, ['fixture' => true]);
                    }
                }
                if ($classLike instanceof Stmt\Enum_ && $classLike->scalarType !== null) {
                    $this->entry('p8', $id . '-tryFrom', 'from', $class, 'tryFrom', ['fixture' => true, 'arg' => $classLike->scalarType->toLowerString() === 'int' ? 1 : 'a']);
                }
            }
        }
    }

    // ----- Writing -----

    /**
     * @param array<string, mixed> $extra
     */
    private function entry(string $family, string $id, string $kind, string $class, string $member, array $extra = []): void
    {
        $this->entries[] = ['id' => $id, 'family' => $family, 'kind' => $kind, 'class' => $class, 'member' => $member] + $extra;
    }

    private function constant(string $family, string $expr): void
    {
        $count = count($this->shared[$family] ?? []);
        $class = sprintf('%s%d', self::className($family), intdiv($count, self::SHARED_SIZE));
        $name = sprintf('C%d', $count);
        $this->shared[$family][] = sprintf('public const %s = %s;', $name, $expr);
        $this->entry($family, $family . '-' . $count, 'const', self::NAMESPACE . '\\' . $class, $name);
    }

    private static function className(string $family): string
    {
        return ucfirst(str_replace(['-', '+'], ['_', 'plus'], $family));
    }

    /**
     * @return list<string>
     */
    private function flushShared(): array
    {
        $files = [];
        foreach ($this->shared as $family => $constants) {
            foreach (array_chunk($constants, self::SHARED_SIZE) as $n => $chunk) {
                $class = sprintf('%s%d', self::className($family), $n);
                $files[] = $this->classFile($class, "final class {$class}\n{\n    " . implode("\n    ", $chunk) . "\n}\n");
            }
        }

        return $files;
    }

    /**
     * @param list<string> $constants
     * @param array<string, mixed> $extra
     */
    private function own(string $family, string $class, string $body, array $constants, array $extra = []): void
    {
        $this->classFile($class, $body);
        foreach ($constants as $constant) {
            $this->entry($family, $class . '-' . $constant, 'const', self::NAMESPACE . '\\' . $class, $constant, $extra + ['program' => $class]);
        }
    }

    /**
     * A program of class-likes, each in a file of its own in `lazy/`; with more than one, also all in one
     * file of `single/`, in the order given (dependencies first), read again there.
     *
     * @param array<string, string> $classLikes short name => declaration
     * @param list<array{0: string, 1: string, 2: string, 3?: array<string, mixed>}> $reads kind, short class, member, extra fields
     * @param bool $separate false when a class-like of the program already has its file from another program
     * @param string|null $group the program whose class-likes this one shares: their entries never meet in a process
     */
    private function program(string $family, string $id, array $classLikes, array $reads, bool $separate = true, ?string $group = null): void
    {
        $group ??= $id;
        $lazy = [];
        foreach ($classLikes as $name => $code) {
            if ($separate || !isset($this->classes[self::NAMESPACE . '\\' . $name])) {
                $this->classFile($name, $code);
            }
            $lazy[] = self::NAMESPACE . '\\' . $name;
        }
        foreach ($reads as $n => $read) {
            $this->entry($family, sprintf('%s-%d', $id, $n), $read[0], self::NAMESPACE . '\\' . $read[1], $read[2], ($read[3] ?? []) + ['preload' => $lazy, 'program' => $group]);
        }
        if (count($classLikes) < 2) {
            return;
        }
        $relative = 'single/' . $id . '.php';
        $this->files[$relative] = self::header(self::SINGLE, true) . implode("\n", $classLikes);
        $singles = [];
        foreach (array_keys($classLikes) as $name) {
            $this->classes[self::SINGLE . '\\' . $name] = $relative;
            $singles[] = self::SINGLE . '\\' . $name;
        }
        foreach ($reads as $n => $read) {
            $this->entry($family, sprintf('%s-%d-s', $id, $n), $read[0], self::SINGLE . '\\' . $read[1], $read[2], ($read[3] ?? []) + ['preload' => $singles, 'program' => $group . '-s']);
        }
    }

    /**
     * A program whose file layout is part of what it tests: several class-likes per file, top-level
     * statements, a class-like inside a function. Written as given, in `lazy/` only.
     *
     * @param array<string, array{string, list<string>}> $files file name => [contents after the namespace, the class-likes it declares]
     * @param list<array{0: string, 1: string, 2: string, 3?: array<string, mixed>}> $reads
     */
    private function layout(string $family, string $id, array $files, array $reads): void
    {
        $preload = [];
        foreach ($files as $file => [$code, $declared]) {
            $relative = 'lazy/' . $file . '.php';
            $this->files[$relative] = self::header(self::NAMESPACE) . $code;
            foreach ($declared as $class) {
                $this->classes[self::NAMESPACE . '\\' . $class] ??= $relative;
            }
            $preload[] = self::NAMESPACE . '\\' . $declared[0];
        }
        foreach ($reads as $n => $read) {
            $this->entry($family, sprintf('%s-%d', $id, $n), $read[0], self::NAMESPACE . '\\' . $read[1], $read[2], ($read[3] ?? []) + ['preload' => array_reverse($preload), 'program' => $id]);
        }
    }

    private function classFile(string $class, string $body): string
    {
        $relative = 'lazy/' . $class . '.php';
        $this->files[$relative] = self::header(self::NAMESPACE) . $body;
        $this->classes[self::NAMESPACE . '\\' . $class] = $relative;

        return $relative;
    }

    private static function header(string $namespace, bool $imports = false): string
    {
        $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n";
        if ($imports) {
            foreach (self::POOL_CLASSES as $class) {
                $header .= 'use ' . self::NAMESPACE . '\\' . $class . ";\n";
            }
            $header .= "\n";
        }

        return $header;
    }
}

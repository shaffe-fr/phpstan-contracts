<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support\ConstantCorpus;

/**
 * Writes the programs of the differential test of {@see \PhpstanContracts\Translate\ConstantEvaluator}:
 * initializers drawn from the grammar, over a pool of boundary values, each with the access that reads it.
 *
 * Programs that cannot stop PHP while it compiles a file share classes (non-enum constants are lazy);
 * the others (typed members, enums, array keys or spreads that can stop the file, the fixture files) have
 * files of their own. Every class is in the namespace `Dc` and in a file named after it, listed in
 * `classmap.php`.
 */
final class Generator
{
    public const NAMESPACE = 'Dc';

    /** @var list<string> the pool of values, as PHP source */
    public const POOL = ['0', '1', '-1', 'PHP_INT_MAX', 'PHP_INT_MIN', '0.0', '-0.0', '1.5', '-1.5', 'NAN', 'INF', "''", "'1'", "'a'", "' 1'", 'true', 'null', '[1]', '[NAN]', '[1 => [NAN]]'];

    /** @var list<string> */
    public const BINARY = ['+', '-', '*', '/', '%', '**', '&', '|', '^', '<<', '>>', '.', '===', '!==', '==', '!=', '<', '<=', '>', '>=', '<=>', '&&', '||', 'and', 'or', 'xor', '??'];

    private const KEYS = ['-5', '-1', '0', '1', 'PHP_INT_MAX - 1', 'PHP_INT_MAX', "'1'", "'01'", "'-0'", "'a'", 'true', 'false', 'null', '1.5', '2.0', '[1]'];

    private const SPREADS = ['[]', "['x']", "[PHP_INT_MAX => 'x']", "['k' => 'x']", "[-3 => 'x']", "'s'"];

    private const TYPES = ['int', 'float', 'string', 'bool', 'null', 'array', 'mixed', '?int', '?float', 'int|float', 'float|string', 'int|string', 'iterable', 'object', '\\UnitEnum', 'E'];

    private const SHARED_SIZE = 400;

    /** @var array<string, string> relative file => contents */
    private array $files = [];

    /** @var array<string, string> class => relative file */
    private array $classes = [];

    /** @var list<array{id: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>}> */
    private array $entries = [];

    /** @var array<string, list<string>> shared class => its constants as `NAME = expr` */
    private array $shared = [];

    /**
     * @return array{array<string, string>, array<string, string>, list<array{id: string, kind: string, class: string, member: string, arg?: int|string, props?: list<string>}>, list<string>}
     *         files, classmap, entries, the files whose class constants share a class
     */
    public function generate(string $fixtureDirectory): array
    {
        $this->pool();
        $this->binary();
        $this->unary();
        $this->literals();
        $this->arrays();
        $this->reads();
        $this->typed();
        $this->enums();
        $this->fixtures($fixtureDirectory);
        $sharedFiles = $this->flushShared();

        return [$this->files, $this->classes, $this->entries, $sharedFiles];
    }

    private function pool(): void
    {
        $constants = [];
        foreach (self::POOL as $index => $value) {
            $constants[] = sprintf('public const V%d = %s;', $index, $value);
        }
        $this->classFile('V', "final class V\n{\n    " . implode("\n    ", $constants) . "\n}\n");
        $this->classFile('E', "enum E\n{\n    case A;\n    case B;\n}\n");
        $this->classFile('Eb', "enum Eb: int\n{\n    case A = 1;\n}\n");
        $this->classFile('Iface', "interface Iface\n{\n}\n");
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
            $this->constant('p1s', sprintf('(V::V%d === V::V%d)', $i, $i));
        }
    }

    private function unary(): void
    {
        foreach (['-', '+', '~', '!'] as $op) {
            foreach (array_keys(self::POOL) as $i) {
                $this->constant('p1u', sprintf('%s(V::V%d)', $op, $i));
            }
        }
        foreach (['E::A->name', 'Eb::A->value', 'E::A->value'] as $expr) {
            $this->constant('p1u', $expr);
        }
    }

    private function literals(): void
    {
        $literals = ['0x7FFFFFFFFFFFFFFF', '0x8000000000000000', '0b' . str_repeat('1', 63), '0b' . str_repeat('1', 64), '0b1' . str_repeat('0', 64), '0777', '0o17',
            '077777777777777777777777', '0o7777777777777777777777777', '1_000', '0x1_0000_0000_0000_0000', '1e3', '.5', '1.', '9223372036854775807', '9223372036854775808',
            '"\\x41\\u{1F600}\\101\\e\\$\\v\\f"', "'\\\\u{zz}'", '"\\\\u{zz}"', '"\\u41"', "<<<X\n      a\n        b\n      X", "<<<'X'\n  \\u{zz}\n  X"];
        foreach ($literals as $literal) {
            $this->constant('p1l', $literal);
        }
        foreach (['PHP_INT_MAX', 'PHP_INT_MIN', 'PHP_INT_SIZE', 'PHP_FLOAT_EPSILON', 'PHP_FLOAT_MAX', 'PHP_FLOAT_MIN', 'PHP_FLOAT_DIG', 'NAN', 'INF', 'M_PI', 'M_E', 'M_LOG2E', 'M_LOG10E', 'M_LN2', 'M_LN10', 'M_PI_2', 'M_PI_4', 'M_1_PI', 'M_2_PI', 'M_2_SQRTPI', 'M_SQRT2', 'M_SQRT1_2', 'M_LNPI', 'M_EULER', 'M_SQRTPI', 'M_SQRT3', '\\M_PI', 'PHP_EOL', 'PHP_OS', 'E_ALL'] as $constant) {
            $this->constant('p1c', $constant);
        }
        mt_srand(20261216);
        for ($n = 0; $n < 200; $n++) {
            $kind = $n % 4;
            $digits = match ($kind) {
                0 => '0x' . self::randomDigits('0123456789abcdef', mt_rand(16, 40), '89abcdef'),
                1 => '0b1' . self::randomDigits('01', mt_rand(63, 140), '01'),
                2 => '0o' . self::randomDigits('01234567', mt_rand(22, 50), '1234567'),
                default => '0' . self::randomDigits('01234567', mt_rand(22, 50), '1234567'),
            };
            $this->constant('p1n', $digits);
        }
        // An octal escape over \377 warns when the file is compiled; a rejected escape stops it with a parse error.
        $this->own('Octal', "final class Octal\n{\n    public const A = 1;\n    public const B = \"\\400\";\n}\n", ['A', 'B']);
        foreach (['"\\u{zz}"', '"\\u{}"', '"\\u{ 41}"'] as $n => $bad) {
            $this->own('Esc' . $n, "final class Esc{$n}\n{\n    public const A = 1;\n    public const B = {$bad};\n}\n", ['A']);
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

    private function arrays(): void
    {
        $forms = [];
        foreach (self::KEYS as $key) {
            $forms[] = [$key . ' => %s', in_array($key, ['[1]', 'null', '1.5'], true)];
        }
        $forms[] = ['%s', false];
        foreach (self::SPREADS as $spread) {
            $forms[] = ['...' . $spread, $spread === "'s'"];
        }
        $item = static fn (array $form, int $position): string => str_contains($form[0], '%s') ? sprintf($form[0], "'v{$position}'") : $form[0];
        $programs = [['[]', false]];
        foreach ($forms as $a) {
            $programs[] = ['[' . $item($a, 0) . ']', $a[1]];
            foreach ($forms as $b) {
                $programs[] = ['[' . $item($a, 0) . ', ' . $item($b, 1) . ']', $a[1] || $b[1]];
            }
        }
        foreach (array_slice($forms, 0, 17) as $a) {
            foreach (array_slice($forms, 0, 17) as $b) {
                $programs[] = ['[' . $item($a, 0) . '] + [' . $item($b, 1) . ']', $a[1] || $b[1]];
            }
        }
        foreach ($programs as $n => [$expr, $risky]) {
            if ($risky) {
                $this->own('Arr' . $n, "final class Arr{$n}\n{\n    public const C = {$expr};\n}\n", ['C']);
            } else {
                $this->constant('p2', $expr);
            }
        }
    }

    private function reads(): void
    {
        $containers = ["[1, 2]", "['a' => 1]", "[-5 => 'x', 'y']", "[]", "[1 => [2 => 3]]", "['' => 1]", "[true]", "[null]", "'abc'", '5', 'null', 'E::A'];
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
        foreach ([0, 2, 4, 9] as $c) {
            foreach ([0, 1, 2, 5] as $k1) {
                foreach ([0, 1, 2, 5] as $k2) {
                    $this->constant('p3', sprintf("R::C%d[R::K%d][R::K%d] ?? 'd'", $c, $k1, $k2));
                }
            }
        }
    }

    private function typed(): void
    {
        $values = [...array_map(static fn (int $i): string => 'V::V' . $i, array_keys(self::POOL)), 'E::A'];
        foreach (self::TYPES as $t => $type) {
            foreach ($values as $v => $value) {
                $name = sprintf('Ty%d_%d', $t, $v);
                $this->own($name, "final class {$name}\n{\n    public const {$type} C = {$value};\n}\n", ['C']);
                $prop = sprintf('Tp%d_%d', $t, $v);
                $this->classFile($prop, "final class {$prop}\n{\n    public {$type} \$p = {$value};\n}\n");
                $this->entries[] = ['id' => $prop, 'kind' => 'new', 'class' => self::NAMESPACE . '\\' . $prop, 'member' => '', 'props' => ['p']];
            }
        }
    }

    private function enums(): void
    {
        foreach (['int', 'string'] as $b => $backing) {
            foreach (array_keys(self::POOL) as $i) {
                $name = sprintf('En%d_%d', $b, $i);
                $this->classFile($name, "enum {$name}: {$backing}\n{\n    case A = V::V{$i};\n    case B = " . ($backing === 'int' ? '7' : "'b'") . ";\n    public const K = 1;\n}\n");
                $this->entries[] = ['id' => $name . '-A', 'kind' => 'const', 'class' => self::NAMESPACE . '\\' . $name, 'member' => 'B'];
                $this->entries[] = ['id' => $name . '-K', 'kind' => 'const', 'class' => self::NAMESPACE . '\\' . $name, 'member' => 'K'];
                $this->entries[] = ['id' => $name . '-from', 'kind' => 'from', 'class' => self::NAMESPACE . '\\' . $name, 'member' => 'tryFrom', 'arg' => $backing === 'int' ? 7 : 'b'];
            }
        }
        // Two cases with one value, and a case read inside another initializer.
        $this->classFile('Dup', "enum Dup: int\n{\n    case A = 1;\n    case B = V::V1;\n}\n");
        $this->entries[] = ['id' => 'Dup-A', 'kind' => 'const', 'class' => self::NAMESPACE . '\\Dup', 'member' => 'A'];
        $this->classFile('Inner', "final class Inner\n{\n    public const C = [Eb::A->value => 'one'];\n}\n");
        $this->entries[] = ['id' => 'Inner-C', 'kind' => 'const', 'class' => self::NAMESPACE . '\\Inner', 'member' => 'C'];
    }

    /**
     * The class files of the rule fixtures, read through the constant `A` that most of them declare.
     */
    private function fixtures(string $directory): void
    {
        foreach (glob($directory . '/*.php') ?: [] as $path) {
            $code = (string) file_get_contents($path);
            $code = str_replace('namespace PhpstanContracts\\Tests\\Fixtures\\ConstantEvaluation;', 'namespace ' . self::NAMESPACE . '\\Fx;', $code);
            $relative = 'fx/' . basename($path);
            $this->files[$relative] = $code;
            preg_match_all('/^(?:final |abstract |readonly )*(?:class|interface|trait|enum) (\w+)/m', $code, $matches);
            foreach ($matches[1] as $class) {
                $this->classes[self::NAMESPACE . '\\Fx\\' . $class] = $relative;
            }
            $main = basename($path, '.php');
            foreach (['A', 'C', 'F', 'O', 'P', 'R', 'T', 'S', 'B', 'NEGATIVE', 'PLUS', 'MIXED'] as $constant) {
                if (preg_match('/const (?:[\w|?\\\\]+ )?' . $constant . ' =/', $code) === 1 && preg_match('/^(?:final |abstract )*(?:class|enum|interface) ' . $main . '\b/m', $code) === 1) {
                    $this->entries[] = ['id' => 'fx-' . $main . '-' . $constant, 'kind' => 'const', 'class' => self::NAMESPACE . '\\Fx\\' . $main, 'member' => $constant, 'fixture' => true];
                }
            }
        }
    }

    private function constant(string $family, string $expr): void
    {
        $count = count($this->shared[$family] ?? []);
        $class = sprintf('%s%d', ucfirst($family), intdiv($count, self::SHARED_SIZE));
        $name = sprintf('C%d', $count);
        $this->shared[$family][] = sprintf('public const %s = %s;', $name, $expr);
        $this->entries[] = ['id' => $family . '-' . $count, 'kind' => 'const', 'class' => self::NAMESPACE . '\\' . $class, 'member' => $name];
    }

    /**
     * @return list<string>
     */
    private function flushShared(): array
    {
        $files = [];
        foreach ($this->shared as $family => $constants) {
            foreach (array_chunk($constants, self::SHARED_SIZE) as $n => $chunk) {
                $class = sprintf('%s%d', ucfirst($family), $n);
                $files[] = $this->classFile($class, "final class {$class}\n{\n    " . implode("\n    ", $chunk) . "\n}\n");
            }
        }

        return $files;
    }

    /**
     * @param list<string> $constants
     */
    private function own(string $class, string $body, array $constants): void
    {
        $this->classFile($class, $body);
        foreach ($constants as $constant) {
            $this->entries[] = ['id' => $class . '-' . $constant, 'kind' => 'const', 'class' => self::NAMESPACE . '\\' . $class, 'member' => $constant];
        }
    }

    private function classFile(string $class, string $body): string
    {
        $relative = 'lazy/' . $class . '.php';
        $this->files[$relative] = "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . self::NAMESPACE . ";\n\n" . $body;
        $this->classes[self::NAMESPACE . '\\' . $class] = $relative;

        return $relative;
    }
}

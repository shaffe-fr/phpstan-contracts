<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support\BuiltinConstantKinds;

use RuntimeException;

/**
 * What the stubs and the C registrations of one php-src release declare, and the kind each name has in that
 * release ({@see kinds()}). {@see table()} keeps the names that every release gives one and the same kind.
 */
final class Declarations
{
    /**
     * The global constants that keep no kind even with one kind in every release: those whose value
     * depends on the system PHP was compiled on, how it is started, its version or its build, and E_STRICT,
     * which PHP 8.4 deprecates, so that reading it there also raises a deprecation. The other names of the
     * refused families (PlatformConstants::family()), such as E_ALL or PHP_BINDIR, keep their one kind: a
     * file check only needs the kind, and the extension still refuses to evaluate their value.
     */
    public const KINDLESS_GLOBALS = [
        'PHP_OS', 'PHP_VERSION', 'PHP_MAJOR_VERSION', 'PHP_MINOR_VERSION', 'PHP_RELEASE_VERSION', 'PHP_VERSION_ID',
        'PHP_EXTRA_VERSION', 'PHP_SAPI', 'PHP_BINARY', 'PHP_MAXPATHLEN', 'PHP_DEBUG', 'PHP_ZTS', 'PHP_FD_SETSIZE',
        'E_STRICT',
    ];

    /** @var array<string, list<array{?int, string}>> global key => [kind, file] from stubs */
    private array $stubGlobals = [];

    /** @var array<string, list<array{?int, string}>> global key => [kind, file:line] from C registrations */
    private array $registrations = [];

    /** @var array<string, list<array{parents: list<string>, constants: list<array{string, ?int}>, file: string}>> lower-cased class => its declarations */
    private array $classes = [];

    public function __construct(public readonly string $release)
    {
    }

    /**
     * @param array{globals: list<array{string, ?int}>, classes: list<array{name: string, parents: list<string>, constants: list<array{string, ?int}>}>} $stub
     */
    public function addStub(string $file, array $stub): void
    {
        foreach ($stub['globals'] as [$key, $kind]) {
            $this->stubGlobals[$key][] = [$kind, $file];
        }
        foreach ($stub['classes'] as $class) {
            $this->classes[$class['name']][] = ['parents' => $class['parents'], 'constants' => $class['constants'], 'file' => $file];
        }
    }

    public function addRegistration(string $key, int $kind, string $where): void
    {
        $this->registrations[$key][] = [$kind, $where];
    }

    /**
     * How many names each source gave: global constants of the stubs, constants of class-likes the stubs
     * declare themselves, and names of the C registrations.
     *
     * @return array{stubGlobals: int, stubClassConstants: int, registrations: int}
     */
    public function counts(): array
    {
        $classConstants = [];
        foreach ($this->classes as $class => $declarations) {
            foreach ($declarations as $declaration) {
                foreach ($declaration['constants'] as [$name]) {
                    $classConstants[$class . '::' . $name] = true;
                }
            }
        }

        return ['stubGlobals' => count($this->stubGlobals), 'stubClassConstants' => count($classConstants), 'registrations' => count($this->registrations)];
    }

    /**
     * The kind of each name in this release, null when it has no single kind. A class-like declared more
     * than once has no kinds, and a constant gets the kinds its class-like inherits from the class-likes it
     * extends or implements, unless it declares the constant itself.
     *
     * @return array{globals: array<string, ?int>, classes: array<string, ?int>} global key, and `class::NAME` with the class in lower case
     * @throws RuntimeException when a stub and a C registration give one name two kinds
     */
    public function kinds(): array
    {
        $globals = [];
        foreach (array_keys($this->stubGlobals + $this->registrations) as $key) {
            $key = (string) $key;
            $stub = self::single($this->stubGlobals[$key] ?? []);
            $registered = self::single($this->registrations[$key] ?? []);
            if (is_int($stub) && is_int($registered) && $stub !== $registered) {
                throw new RuntimeException(sprintf(
                    '%s: the stubs declare %s with kind %d (%s) and a C registration with kind %d (%s). php-src generates the registration from the stub, so the scan misread one of them: look at both files.',
                    $this->release,
                    $key,
                    $stub,
                    implode(', ', array_column($this->stubGlobals[$key], 1)),
                    $registered,
                    implode(', ', array_column($this->registrations[$key], 1)),
                ));
            }
            $globals[$key] = $stub === false ? ($registered === false ? null : $registered) : ($registered === false || $stub === $registered ? $stub : null);
        }
        $classes = [];
        $memo = [];
        foreach (array_keys($this->classes) as $class) {
            foreach ($this->effective((string) $class, $memo, []) as $name => $kind) {
                $classes[$class . '::' . $name] = $kind;
            }
        }

        return ['globals' => $globals, 'classes' => $classes];
    }

    /**
     * The names that every release gives one and the same kind, without the refused global names.
     *
     * @param list<array{globals: array<string, ?int>, classes: array<string, ?int>}> $releases
     * @param list<string> $refused global names that stay without a kind
     * @return array{globals: array<string, int>, classes: array<string, int>}
     */
    public static function table(array $releases, array $refused): array
    {
        $table = ['globals' => [], 'classes' => []];
        foreach (['globals', 'classes'] as $part) {
            foreach ($releases[0][$part] ?? [] as $key => $kind) {
                if ($kind === null || ($part === 'globals' && in_array($key, $refused, true))) {
                    continue;
                }
                foreach ($releases as $release) {
                    if (($release[$part][$key] ?? null) !== $kind) {
                        continue 2;
                    }
                }
                $table[$part][(string) $key] = $kind;
            }
            ksort($table[$part], SORT_STRING);
        }

        return $table;
    }

    /**
     * @param list<array{?int, string}> $declarations
     * @return int|false|null the one kind of every declaration, false when there is none, null when they differ or one has no kind
     */
    private static function single(array $declarations): int|false|null
    {
        $kinds = array_unique(array_map(static fn (array $declaration): string => var_export($declaration[0], true), $declarations));
        if ($kinds === []) {
            return false;
        }

        return count($kinds) === 1 ? $declarations[0][0] : null;
    }

    /**
     * @param array<string, array<string, ?int>> $memo
     * @param array<string, true> $visiting
     * @return array<string, ?int> constant name => kind
     */
    private function effective(string $class, array &$memo, array $visiting): array
    {
        if (isset($memo[$class])) {
            return $memo[$class];
        }
        $declarations = $this->classes[$class] ?? [];
        if (count($declarations) !== 1 || isset($visiting[$class])) {
            return [];
        }
        $visiting[$class] = true;
        $own = [];
        foreach ($declarations[0]['constants'] as [$name, $kind]) {
            $own[$name] = array_key_exists($name, $own) && $own[$name] !== $kind ? null : $kind;
        }
        $inherited = [];
        foreach ($declarations[0]['parents'] as $parent) {
            foreach ($this->effective($parent, $memo, $visiting) as $name => $kind) {
                if (array_key_exists($name, $own)) {
                    continue;
                }
                $inherited[$name] = array_key_exists($name, $inherited) && $inherited[$name] !== $kind ? null : $kind;
            }
        }

        return $memo[$class] = $own + $inherited;
    }
}

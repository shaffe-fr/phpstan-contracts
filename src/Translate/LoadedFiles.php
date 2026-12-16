<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PHPStan\Reflection\ClassReflection;

/**
 * What PHP has necessarily done before the verified code runs: it has compiled the files of the class of
 * the verified method and of its parents, interfaces and traits, and declared those class-likes (the
 * verified chain). The other class-likes of these files are not certainly declared: the include of the
 * file can have stopped after the verified class.
 */
final class LoadedFiles
{
    /**
     * @param array<string, true> $files real paths, lower-cased on Windows
     * @param array<string, true> $declared lower-case class names of the verified chain
     */
    private function __construct(
        private readonly array $files,
        private readonly array $declared,
    ) {
    }

    public static function of(?ClassReflection $class): self
    {
        if ($class === null) {
            return self::none();
        }
        $files = [];
        $declared = [];
        foreach ([$class, ...array_values($class->getAncestors())] as $member) {
            $declared[strtolower($member->getName())] = true;
            $file = $member->getFileName();
            if (!$member->isBuiltin() && $file !== null) {
                $files[self::key($file)] = true;
            }
        }

        return new self($files, $declared);
    }

    public static function none(): self
    {
        return new self([], []);
    }

    public function compiled(string $path): bool
    {
        return isset($this->files[self::key($path)]);
    }

    public function declared(string $class): bool
    {
        return isset($this->declared[strtolower(ltrim($class, '\\'))]);
    }

    public static function key(string $path): string
    {
        $real = realpath($path) ?: $path;

        return PHP_OS_FAMILY === 'Windows' ? strtolower($real) : $real;
    }
}

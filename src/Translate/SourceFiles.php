<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PhpstanContracts\Exception\VerificationRejected;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPStan\Reflection\ClassReflection;

/**
 * The PHP files the translation reads directly: the bodies of called methods and
 * constructors, and the files defining global constants. Each read is recorded in
 * {@see Lookups}, also when the statements come from the cache, so that every proof
 * that reads a file depends on it.
 *

 * The cache is keyed by the contents, so an edited file is parsed again. The contents are only read
 * again when the file changed on disk, see {@see contentsKey()}.
 */
final class SourceFiles
{
    /** The files whose statements are kept. */
    private const CAPACITY = 256;

    /** The total source they can have, as the statements of a file take about 70 times its size in memory. */
    private const CAPACITY_BYTES = 1024 * 1024;

    /** How long a file must have been left alone to trust its modification time, which counts whole seconds and can be rounded. */
    private const SETTLED_SECONDS = 3;

    private const UNREADABLE = 'unreadable';

    private const UNPARSABLE = 'unparsable';

    /** @var array<string, array<Node>|self::UNPARSABLE> sha1 of the contents => statements with every name resolved, the least recently used first */
    private array $parsed = [];

    /** @var array<string, int> sha1 of the contents => their size, for what is in {@see self::$parsed} */
    private array $sizes = [];

    /** @var array<string, array{string, string}> path => what stat() said when the file was read, and the sha1 of its contents */
    private array $keys = [];

    private readonly Parser $parser;

    public function __construct(private readonly Lookups $lookups)
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * @return array<Node>
     */
    public function parse(string $path, int $line): array
    {
        $statements = $this->load($path);

        return match ($statements) {
            self::UNREADABLE => throw new VerificationRejected(sprintf('Cannot read %s.', $path), $line),
            self::UNPARSABLE => throw new VerificationRejected(sprintf('Cannot parse %s.', $path), $line),
            default => $statements,
        };
    }

    /**
     * Like {@see parse()}, for a caller that turns the failure into its own message.
     *
     * @return array<Node>|string the statements, or why they cannot be had: `%s cannot be read` or `%s cannot be parsed`
     */
    public function tryParse(string $path): array|string
    {
        $statements = $this->load($path);

        return match ($statements) {
            self::UNREADABLE => sprintf('%s cannot be read', $path),
            self::UNPARSABLE => sprintf('%s cannot be parsed', $path),
            default => $statements,
        };
    }

    /**
     * Every declaration of a class in parsed statements. More than one means the file
     * declares it under conditions, which only running the file decides between, while
     * PHPStan reflects the first.
     *
     * @param array<Node> $statements
     * @return list<ClassLike>
     */
    public static function declarations(array $statements, string $className): array
    {
        /** @var list<ClassLike> */
        return (new NodeFinder())->find(
            $statements,
            static fn (Node $node): bool => $node instanceof ClassLike
                && $node->namespacedName !== null
                && strcasecmp($node->namespacedName->toString(), $className) === 0,
        );
    }

    /**
     * The first of a class and its ancestors (parents, interfaces, traits) that its file
     * declares more than once, with that file. The method, constructor, destructor,
     * properties and constants that PHPStan reflects can come from any of them, so any of
     * them declared twice makes the code that runs unknown.
     *
     * @return array{ClassReflection, string}|string|null the class and its file, why a file cannot be had (see {@see tryParse()}), or null when each is declared once
     */
    public function declaredMoreThanOnce(ClassReflection $class): array|string|null
    {
        foreach ($class->getAncestors() as $candidate) {
            // Null for a class built into PHP or an extension, or not in a file on disk.
            $file = $candidate->getFileName();
            if ($file === null) {
                continue;
            }
            $statements = $this->tryParse($file);
            if (is_string($statements)) {
                return $statements;
            }
            if (count(self::declarations($statements, $candidate->getName())) > 1) {
                return [$candidate, $file];
            }
        }

        return null;
    }

    /**
     * How an ancestor returned by {@see declaredMoreThanOnce()} relates to the class, such
     * as `parent class` or `trait`.
     */
    public static function relation(ClassReflection $ancestor, ClassReflection $class): string
    {
        return match (true) {
            $ancestor->isInterface() => 'interface',
            $ancestor->isTrait() => 'trait',
            $class->getParentClass()?->getName() === $ancestor->getName() => 'parent class',
            default => 'ancestor class',
        };
    }

    /**
     * @return array<Node>|self::UNREADABLE|self::UNPARSABLE
     */
    private function load(string $path): array|string
    {
        $this->lookups->recordFile($path);

        $state = self::stateOf($path);
        $key = $this->knownKey($path, $state);
        $code = null;
        if ($key === null || !isset($this->parsed[$key])) {
            $code = @file_get_contents($path);
            if ($code === false) {
                return self::UNREADABLE;
            }
            $key = $this->remember($path, $state, sha1($code));
        }
        if ($code === null || isset($this->parsed[$key])) {
            $statements = $this->parsed[$key];
            unset($this->parsed[$key]);

            return $this->parsed[$key] = $statements;
        }

        try {
            // Original names too, so that a message can quote a call as it is written.
            $statements = (new NodeTraverser(new NameResolver(null, ['preserveOriginalNames' => true])))->traverse($this->parser->parse($code) ?? []);
        } catch (Error) {
            $statements = self::UNPARSABLE;
        }

        $this->parsed[$key] = $statements;
        $this->sizes[$key] = strlen($code);
        while (count($this->parsed) > self::CAPACITY || (count($this->parsed) > 1 && array_sum($this->sizes) > self::CAPACITY_BYTES)) {
            $oldest = array_key_first($this->parsed);
            unset($this->parsed[$oldest], $this->sizes[$oldest]);
        }

        return $statements;
    }

    /**
     * A key that changes with the contents of the file, or null when it cannot be read. The file is only
     * read again when stat() says that it changed, or when it was written too recently to tell.
     */
    public function contentsKey(string $path): ?string
    {
        $state = self::stateOf($path);
        $key = $this->knownKey($path, $state);
        if ($key !== null) {
            return $key;
        }
        $hash = @sha1_file($path);

        return $hash === false ? null : $this->remember($path, $state, $hash);
    }

    /**
     * @param string|null $state what {@see stateOf()} says now
     */
    private function knownKey(string $path, ?string $state): ?string
    {
        $known = $this->keys[$path] ?? null;

        return $known !== null && $known[0] === $state ? $known[1] : null;
    }

    /**
     * @param string|null $state what {@see stateOf()} said before the contents were read
     */
    private function remember(string $path, ?string $state, string $key): string
    {
        if ($state === null) {
            unset($this->keys[$path]);
        } else {
            $this->keys[$path] = [$state, $key];
        }

        return $key;
    }

    /**
     * What identifies a version of the file without reading it, or null when that cannot be trusted: the
     * file has no stat(), or it was written so recently that another write could leave the same time.
     */
    private static function stateOf(string $path): ?string
    {
        clearstatcache(false, $path);
        $stat = @stat($path);
        if ($stat === false || $stat['mtime'] > time() - self::SETTLED_SECONDS) {
            return null;
        }

        return implode(':', [$stat['mtime'], $stat['ctime'], $stat['size'], $stat['ino']]);
    }
}

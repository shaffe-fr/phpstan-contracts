<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Tests\Fixtures\FileEdges\EdgeBase;
use PhpstanContracts\Tests\Fixtures\FileEdges\EdgeHolder;
use PhpstanContracts\Tests\Fixtures\FileEdges\EdgeMid;
use PhpstanContracts\Translate\ConstantEvaluator;
use PhpstanContracts\Translate\FileCheck;
use PhpstanContracts\Translate\LoadedFiles;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\SourceFiles;
use PHPStan\Testing\PHPStanTestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The files that the declarations of a file need are memoized, and a file that asks for them again
 * is checked against them just as the first one was: each call records what computing them read, so
 * the result cache of the asking file depends on the files that decide the edges.
 */
final class FileCheckEdgesTest extends PHPStanTestCase
{
    private Lookups $lookups;
    private FileCheck $fileCheck;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new Lookups(self::createReflectionProvider());
        $this->fileCheck = (new ConstantEvaluator($this->lookups, new SourceFiles($this->lookups)))->fileCheck();
    }

    public function testAnotherFrameThatAsksForTheSameEdgesRecordsTheSameFiles(): void
    {
        $holder = LoadedFiles::key(self::fileOf(EdgeHolder::class));
        $mid = LoadedFiles::key(self::fileOf(EdgeMid::class));

        [$first, $firstRead] = $this->lookups->capture(fn (): array => $this->edges($holder));
        [$second, $secondRead] = $this->lookups->capture(fn (): array => $this->edges($holder));

        self::assertSame([$mid], $first, 'The constant of the holder reads a class of another file.');
        self::assertSame($first, $second);
        $expected = [self::fileOf(EdgeHolder::class), self::fileOf(EdgeMid::class), self::fileOf(EdgeBase::class)];
        self::assertEqualsCanonicalizing($expected, $firstRead->files);
        self::assertEqualsCanonicalizing($firstRead->files, $secondRead->files, 'The second frame reads the files that decided the edges too.');
    }

    public function testTheEnclosingFrameKeepsWhatAMemoizedCallRecords(): void
    {
        $holder = LoadedFiles::key(self::fileOf(EdgeHolder::class));
        $this->edges($holder);
        $this->lookups->drain();

        $this->edges($holder);

        self::assertContains(self::fileOf(EdgeBase::class), $this->lookups->drain()->files);
    }

    /**
     * @return list<string>
     */
    private function edges(string $key): array
    {
        $edges = (new ReflectionMethod(FileCheck::class, 'edges'))->invoke($this->fileCheck, $key);
        self::assertIsArray($edges);

        return array_values(array_map(strval(...), $edges));
    }

    /**
     * @param class-string $class
     */
    private static function fileOf(string $class): string
    {
        return (string) realpath((string) (new ReflectionClass($class))->getFileName());
    }
}

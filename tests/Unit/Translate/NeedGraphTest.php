<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\NeedGraph;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cycle test of the declaration order (check 7): a file is refused when a file it needs needs it back,
 * whichever files are asked about first.
 */
final class NeedGraphTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, list<string>>, array<string, string|null>}>
     */
    public static function graphs(): iterable
    {
        yield 'no cycle' => [['a' => ['b'], 'b' => ['c'], 'c' => []], ['a' => null, 'b' => null, 'c' => null]];
        yield 'two files' => [['a' => ['b'], 'b' => ['a']], ['a' => 'b', 'b' => 'a']];
        yield 'three files' => [['a' => ['b'], 'b' => ['c'], 'c' => ['a']], ['a' => 'b', 'b' => 'c', 'c' => 'a']];
        yield 'a file that reaches a cycle it is not on' => [['x' => ['a'], 'a' => ['b'], 'b' => ['a']], ['x' => null, 'a' => 'b', 'b' => 'a']];
        yield 'the first need that reaches back' => [['a' => ['c', 'b'], 'b' => ['a'], 'c' => []], ['a' => 'b', 'b' => 'a', 'c' => null]];
        // A need inside the same file is not an edge; an edge to itself is ignored if a caller adds one.
        yield 'an edge to itself' => [['a' => ['a']], ['a' => null]];
    }

    /**
     * @param array<string, list<string>> $edges
     * @param array<string, string|null> $expected
     */
    #[DataProvider('graphs')]
    public function testCycles(array $edges, array $expected): void
    {
        foreach ([array_keys($expected), array_reverse(array_keys($expected))] as $order) {
            $graph = new NeedGraph(static fn (string $file): array => $edges[$file] ?? []);
            $answers = [];
            foreach ($order as $file) {
                $answers[$file] = $graph->cycleThrough($file);
            }
            ksort($answers);
            $sorted = $expected;
            ksort($sorted);
            self::assertSame($sorted, $answers, 'in the order ' . implode(', ', $order));
        }
    }

    public function testReaches(): void
    {
        $graph = new NeedGraph(static fn (string $file): array => ['a' => ['b'], 'b' => ['c']][$file] ?? []);

        self::assertTrue($graph->reaches('a', 'c'));
        self::assertTrue($graph->reaches('a', 'a'));
        self::assertFalse($graph->reaches('c', 'a'));
        self::assertFalse($graph->reaches('b', 'a'));
    }
}

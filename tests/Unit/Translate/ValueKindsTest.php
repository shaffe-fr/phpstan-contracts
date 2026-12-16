<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\ValueKinds;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `mayFold()` decides which array literals the file check checks: PHP folds a literal while compiling
 * only when every item folds, short circuits included. The bodies below were run on PHP 8.5.12 and
 * 8.3.30 next to the key `[1]` (design section 0): the first five stop the file, the others do not.
 */
final class ValueKindsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function bodies(): iterable
    {
        foreach (['false && $y', 'true ? 1 : $z', '1 ?: $y', '1 ?? $y', '__CLASS__'] as $folds) {
            yield $folds => [$folds, true];
        }
        foreach (['$y', '$y && false', 'false xor $y', '$y ?? 1', '$y ? 1 : 2', '$y ?: 1', 'true ? $y : $z', 'isset($y)', 'empty($y)', 'static::A', 'self::$p', 'match (1) { default => 1 }', 'new \stdClass', 'fn() => 1', '(int) $y', '-$y', '[$y]', '$y . \'a\'', '$y instanceof \stdClass', 'strlen(\'a\')'] as $never) {
            yield $never => [$never, false];
        }
    }

    #[DataProvider('bodies')]
    public function testMayFold(string $item, bool $folds): void
    {
        $statement = ((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php [' . $item . ', [1] => 2];') ?? [])[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);
        self::assertInstanceOf(Array_::class, $statement->expr);
        self::assertSame($folds, ValueKinds::mayFold($statement->expr->items[0]->value));
    }
}

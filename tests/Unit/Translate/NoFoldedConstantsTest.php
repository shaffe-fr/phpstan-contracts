<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PHPUnit\Framework\TestCase;

/**
 * The translation never takes a value from PHPStan's fold of an initializer, nor from BetterReflection's
 * cached initializer expressions, which print a literal again from its value. The one exception is
 * PhpDocFold, which reads the fold only to refuse a PHPDoc type when it differs from the evaluator's value.
 */
final class NoFoldedConstantsTest extends TestCase
{
    private const FORBIDDEN = ['InitializerExprTypeResolver', 'getValueType(', 'getValueExpr(', 'getBackingValueType(', 'getDefaultValue(', 'getValueExpression(', 'getDefaultValueExpression('];

    private const ALLOWED = ['PhpDocFold.php'];

    public function testNoSourceReadsAFoldedConstant(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php' || in_array($file->getFilename(), self::ALLOWED, true)) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            foreach (self::FORBIDDEN as $name) {
                if (str_contains($code, $name)) {
                    $found[] = $file->getFilename() . ': ' . $name;
                }
            }
        }

        self::assertSame([], $found);
    }
}

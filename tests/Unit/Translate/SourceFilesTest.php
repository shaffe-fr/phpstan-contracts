<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpParser\Node;
use PhpstanContracts\Translate\Lookups;
use PhpstanContracts\Translate\SourceFiles;
use PHPStan\Testing\PHPStanTestCase;

/**
 * The statements of a file are kept, and the file is not read again while it does not change. Whatever is
 * kept, an edit must be seen, and every read must be recorded as a dependency.
 */
final class SourceFilesTest extends PHPStanTestCase
{
    private string $directory;

    private Lookups $lookups;

    private SourceFiles $sources;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'contracts-sources-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->lookups = new Lookups(self::createReflectionProvider());
        $this->sources = new SourceFiles($this->lookups);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function testAFileThatDidNotChangeIsParsedOnceAndRecordedEachTime(): void
    {
        $file = $this->write('a.php', '<?php return 1;', 100);

        $first = $this->sources->parse($file, 1);
        self::assertContains(realpath($file), array_map(realpath(...), $this->lookups->drain()->files));

        self::assertSame($first, $this->sources->parse($file, 1), 'the same statements, not a copy');
        self::assertContains(realpath($file), array_map(realpath(...), $this->lookups->drain()->files), 'a proof that uses what is kept depends on the file too');
    }

    public function testAnEditIsSeen(): void
    {
        $file = $this->write('a.php', '<?php return 1;', 100);
        $key = $this->sources->contentsKey($file);
        self::assertSame('1', $this->returned($file));

        // The same size, so only the time tells.
        $this->write('a.php', '<?php return 2;', 50);

        self::assertNotSame($key, $this->sources->contentsKey($file));
        self::assertSame('2', $this->returned($file));
    }

    public function testAnEditThatLeavesTheSameTimeAndSizeIsSeenWhileTheFileIsFresh(): void
    {
        $file = $this->write('a.php', '<?php return 1;');
        $time = filemtime($file);
        $key = $this->sources->contentsKey($file);
        self::assertSame('1', $this->returned($file));

        file_put_contents($file, '<?php return 2;');
        touch($file, (int) $time);

        self::assertNotSame($key, $this->sources->contentsKey($file), 'a time of a whole second does not tell two writes apart');
        self::assertSame('2', $this->returned($file));
    }

    public function testAFileThatGoesAwayOrCannotBeParsedIsSaidSo(): void
    {
        $file = $this->write('a.php', '<?php return 1;', 100);
        $broken = $this->write('broken.php', '<?php return return;', 100);
        self::assertIsArray($this->sources->tryParse($file));
        self::assertIsString($this->sources->tryParse($broken));
        self::assertStringContainsString('cannot be parsed', (string) $this->message($broken), 'the failure is kept too');

        unlink($file);

        self::assertNull($this->sources->contentsKey($file));
        self::assertStringContainsString('cannot be read', (string) $this->message($file));
    }

    public function testAHundredFilesAreKeptAtOnceButNotTheirWholeSourceWhenItIsLarge(): void
    {
        $small = [];
        for ($index = 0; $index < 100; ++$index) {
            $file = $this->write('small' . $index . '.php', '<?php return ' . $index . ';', 100);
            $small[$file] = $this->sources->parse($file, 1);
        }
        foreach ($small as $file => $statements) {
            self::assertSame($statements, $this->sources->parse($file, 1));
        }

        $padding = '// ' . str_repeat('x', 600 * 1024);
        $first = $this->write('large1.php', "<?php return 1;\n" . $padding, 100);
        $second = $this->write('large2.php', "<?php return 2;\n" . $padding, 100);
        $before = $this->sources->parse($first, 1);
        self::assertSame($before, $this->sources->parse($first, 1));
        $this->sources->parse($second, 1);

        self::assertNotSame($before, $this->sources->parse($first, 1), 'the two do not fit together, so the first was parsed again');
    }

    private function write(string $name, string $code, int $secondsAgo = 0): string
    {
        $file = $this->directory . DIRECTORY_SEPARATOR . $name;
        file_put_contents($file, $code);
        if ($secondsAgo > 0) {
            touch($file, time() - $secondsAgo);
        }

        return $file;
    }

    private function message(string $file): ?string
    {
        $result = $this->sources->tryParse($file);

        return is_string($result) ? $result : null;
    }

    private function returned(string $file): string
    {
        $statement = $this->sources->parse($file, 1)[0] ?? null;
        self::assertInstanceOf(Node\Stmt\Return_::class, $statement);
        self::assertInstanceOf(Node\Scalar\Int_::class, $statement->expr);

        return (string) $statement->expr->value;
    }
}

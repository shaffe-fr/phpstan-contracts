<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Rule\PlatformProofs;
use PhpstanContracts\Tests\Support\PlatformOrderProbe;
use PhpstanContracts\Translate\Platform;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * A memo filled for one platform never answers for another, whichever platform is encoded first: CycleA.php
 * holds a global constant that reads CycleB on Windows only, and CycleB extends CycleA, so the files need each
 * other on Windows and not elsewhere. Each test runs in a process of its own, so that it starts with the memos
 * of a new container, and encodes the platforms in another order: both see the same proofs.
 *
 * @extends RuleTestCase<PlatformOrderProbe>
 */
final class PlatformMemoOrderTest extends RuleTestCase
{
    private const FIXTURES = __DIR__ . '/../Fixtures/PlatformConstants/Cycle/';

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        putenv('UNIQUE_TEST_TOKEN');
        unset($_ENV['UNIQUE_TEST_TOKEN'], $_SERVER['UNIQUE_TEST_TOKEN']);

        return [__DIR__ . '/../../extension.neon', __DIR__ . '/../config/default.neon', __DIR__ . '/../config/platform-checks.neon'];
    }

    protected function getRule(): Rule
    {
        return new PlatformOrderProbe(self::getContainer()->getByType(ContractReader::class), self::getContainer()->getByType(PlatformProofs::class));
    }

    #[RunInSeparateProcess]
    public function testWindowsFirst(): void
    {
        $this->assertProofsWhenEncodedIn([Platform::Windows, Platform::Linux, Platform::MacOs]);
    }

    #[RunInSeparateProcess]
    public function testWindowsLast(): void
    {
        $this->assertProofsWhenEncodedIn([Platform::Linux, Platform::MacOs, Platform::Windows]);
    }

    /**
     * @param list<Platform> $order
     */
    private function assertProofsWhenEncodedIn(array $order): void
    {
        PlatformOrderProbe::$targets = $order;
        $errors = $this->gatherAnalyserErrors([self::FIXTURES . 'CycleReader.php']);
        $messages = array_map(static fn ($error): string => $error->getMessage(), $errors);

        self::assertCount(2, $messages, implode("\n", $messages));
        self::assertSame('linux, macos: encoded', $messages[0]);
        self::assertStringStartsWith('windows: rejected: ', $messages[1]);
        self::assertStringContainsString('PHP compiles the whole file that declares PhpstanContracts\Tests\Fixtures\PlatformConstants\Cycle\CycleA', $messages[1]);
        self::assertStringContainsString('and loading that file needs this file again, so PHP throws a "not found" Error when one of these classes is loaded first. Move the classes so that the two files do not need each other.', $messages[1]);
    }
}

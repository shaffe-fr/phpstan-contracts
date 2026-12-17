<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Contract\ContractReader;
use PhpstanContracts\Rule\PlatformProofs;
use PhpstanContracts\Smt\Smt;
use PhpstanContracts\Solver\ProofCache;
use PhpstanContracts\Solver\ScriptRenderer;
use PhpstanContracts\Tests\Fixtures\PlatformConstants\EveryConstant;
use PhpstanContracts\Tests\Support\PlatformScriptProbe;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformConstants;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use ReflectionClass;

/**
 * What a platform's value does to the answer that Z3's proof cache remembers: the value is part of the script
 * of the method, the cache is keyed by the script, so a value that changes in {@see PlatformConstants} is a
 * key that is not found, and platforms that share a value share one entry.
 *
 * @extends RuleTestCase<PlatformScriptProbe>
 */
final class PlatformProofKeysTest extends RuleTestCase
{
    /** the fixture method => the constant it returns */
    private const METHODS = [
        'lineBreak' => 'PHP_EOL',
        'directorySeparator' => 'DIRECTORY_SEPARATOR',
        'pathSeparator' => 'PATH_SEPARATOR',
        'systemFamily' => 'PHP_OS_FAMILY',
        'libraryExtension' => 'PHP_SHLIB_SUFFIX',
    ];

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
        return new PlatformScriptProbe(
            self::getContainer()->getByType(ContractReader::class),
            self::getContainer()->getByType(PlatformProofs::class),
            self::getContainer()->getByType(ScriptRenderer::class),
        );
    }

    public function testTheScriptOfEachPlatformHoldsItsValueAndPlatformsThatShareAValueShareTheScript(): void
    {
        PlatformScriptProbe::forget();
        self::assertSame([], $this->gatherAnalyserErrors([(string) (new ReflectionClass(EveryConstant::class))->getFileName()]));

        $cache = new ProofCache(null);
        $scripts = PlatformScriptProbe::collected();
        self::assertSame(array_keys(self::METHODS), array_keys($scripts), 'Each method is encoded.');

        foreach (self::METHODS as $method => $name) {
            $platformsOfValue = [];
            foreach (Platform::cases() as $platform) {
                $platformsOfValue[PlatformConstants::valueOn($name, $platform)][] = $platform->value;
            }

            $groups = $scripts[$method];
            self::assertSame(array_values($platformsOfValue), array_column($groups, 0), sprintf('%s: one group for each value, in canonical order.', $name));

            $keys = [];
            foreach ($groups as [$platforms, $script]) {
                $value = PlatformConstants::valueOn($name, Platform::from($platforms[0]));
                self::assertStringContainsString(Smt::stringLiteral($value)->smt, $script, sprintf('%s: the script of %s holds its value.', $name, implode(', ', $platforms)));
                $keys[] = $cache->key(PHP_BINARY, $script);
            }
            self::assertCount(count($groups), array_unique($keys), sprintf('%s: a value that differs is a key that differs.', $name));
        }
    }
}

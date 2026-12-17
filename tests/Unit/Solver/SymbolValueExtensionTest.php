<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Solver;

use PhpstanContracts\Solver\SymbolValueExtension;
use PhpstanContracts\Translate\Platforms;
use PHPStan\Testing\PHPStanTestCase;

final class SymbolValueExtensionTest extends PHPStanTestCase
{
    private SymbolValueExtension $extension;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension = new SymbolValueExtension(self::createReflectionProvider(), new Platforms(['linux' => true, 'macos' => true, 'windows' => true]));
    }

    public function testAFunctionIsFoundOrMissing(): void
    {
        self::assertSame('found', $this->extension->getValue('function:abs'));
        self::assertSame('missing', $this->extension->getValue('function:phpstancontracts\tests\nowhere'));
    }

    public function testAConstantIsFoundOrMissing(): void
    {
        self::assertSame('found', $this->extension->getValue('constant:PHP_INT_MAX'));
        self::assertSame('found', $this->extension->getValue('constant:PhpstanContracts\Tests\Fixtures\SEVEN'));
        self::assertSame('missing', $this->extension->getValue('constant:PhpstanContracts\Tests\NOWHERE'));
    }

    public function testAnUnknownKeyIsMissing(): void
    {
        self::assertSame('missing', $this->extension->getValue('class:abs'));
        self::assertSame('missing', $this->extension->getValue('abs'));
    }

    public function testKeysAreStoredUnchanged(): void
    {
        self::assertSame('function:app\abs', $this->extension->keyToResultCache('function:app\abs'));
        self::assertSame('constant:App\LIMIT', $this->extension->keyFromResultCache('constant:App\LIMIT'));
        self::assertSame('platforms:targets', $this->extension->keyToResultCache('platforms:targets'));
        self::assertSame('platforms:targets', $this->extension->keyFromResultCache('platforms:targets'));
    }

    public function testThePlatformsKeyIsTheEffectiveSet(): void
    {
        self::assertSame('linux,macos,windows', $this->extension->getValue('platforms:targets'));
    }

    /**
     * The result of every method with a contract is kept in PHPStan's result cache with this value, so a
     * different value re-analyses it: the platform set is part of the cache key of every such result.
     */
    public function testADifferentEffectiveSetGivesADifferentValue(): void
    {
        $values = [];
        foreach ([
            [true, true, true],
            [true, true, false],
            [true, false, true],
            [false, true, true],
            [true, false, false],
            [false, false, false],
        ] as [$linux, $macos, $windows]) {
            $extension = new SymbolValueExtension(
                self::createReflectionProvider(),
                new Platforms(['linux' => $linux, 'macos' => $macos, 'windows' => $windows]),
            );
            $values[] = $extension->getValue('platforms:targets');
        }

        self::assertSame(['linux,macos,windows', 'linux,macos', 'linux,windows', 'macos,windows', 'linux', ''], $values);
        self::assertSame($values, array_unique($values));
    }

    public function testTheOtherKindsDoNotDependOnThePlatforms(): void
    {
        $none = new SymbolValueExtension(self::createReflectionProvider(), new Platforms(['linux' => false, 'macos' => false, 'windows' => false]));

        self::assertSame('found', $none->getValue('function:abs'));
        self::assertSame('missing', $none->getValue('platforms:other'));
        self::assertSame('missing', $none->getValue('platforms:'));
    }
}

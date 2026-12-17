<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpstanContracts\Translate\PhpDocFold;
use PhpstanContracts\Translate\Platform;
use PhpstanContracts\Translate\PlatformConstants;
use PHPStan\Testing\PHPStanTestCase;

/**
 * A PHPDoc type that names a platform constant is accepted on a platform only when PHPStan's type of the
 * constant contains its value there. PHPStan writes these types as unions in its own source, so this runs
 * on every CI job, with the lowest supported PHPStan included, to catch a version whose union misses a
 * system.
 */
final class PhpStanPlatformTypesTest extends PHPStanTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../../extension.neon'];
    }

    public function testPhpStanTypesEachPlatformConstantWithTheValueOfEverySystem(): void
    {
        $fold = self::getContainer()->getByType(PhpDocFold::class);
        $missing = [];
        foreach (PlatformConstants::names() as $name) {
            foreach (Platform::cases() as $platform) {
                $difference = $fold->globalContainment($name, PlatformConstants::valueOn($name, $platform));
                if ($difference !== null) {
                    $missing[] = sprintf('%s on %s: PHPStan types it %s', $name, $platform->label(), $difference);
                }
            }
        }

        self::assertSame([], $missing);
        self::assertCount(5, PlatformConstants::names());
    }
}

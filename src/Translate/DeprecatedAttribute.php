<?php

declare(strict_types=1);

namespace PhpstanContracts\Translate;

use PHPStan\Reflection\AttributeReflection;

/**
 * The `#[\Deprecated]` test, by attribute name rather than isDeprecated(), which also counts the
 * `@deprecated` PHPDoc tag, and so that the verdict does not depend on the PHP version running
 * PHPStan: the attribute has an effect from PHP 8.4 on.
 */
final class DeprecatedAttribute
{
    /**
     * @param list<string> $attributeNames resolved names
     */
    public static function among(array $attributeNames): bool
    {
        foreach ($attributeNames as $name) {
            if (strcasecmp(ltrim($name, '\\'), 'Deprecated') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<AttributeReflection> $attributes
     */
    public static function amongReflected(array $attributes): bool
    {
        return self::among(array_map(static fn (AttributeReflection $attribute): string => $attribute->getName(), $attributes));
    }
}

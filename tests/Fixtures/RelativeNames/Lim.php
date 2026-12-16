<?php

declare(strict_types=1);

// A class of the global namespace, which `namespace\Lim` names only in the global namespace
// (RelativeNameRuleTest). Nothing declares a Lim in the namespace of RelativeNames.
final class Lim
{
    public const MAX = 5;
}

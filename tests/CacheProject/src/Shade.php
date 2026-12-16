<?php

declare(strict_types=1);

namespace CacheProject;

enum Shade: string
{
    case Light = 'light';
    case Dark = ShadeBase::DARK;
}

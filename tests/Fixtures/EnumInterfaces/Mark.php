<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

enum Mark: string implements ParsingTwice
{
    case Good = 'good';
    case Bad = 'bad';
}

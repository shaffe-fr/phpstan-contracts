<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\PlatformConstants\Cycle;

/*
 * PHP evaluates this constant when it includes the file. On Windows it reads CycleB, whose file needs this
 * one again (CycleB extends CycleA); on Linux and macOS it reads nothing. Never loaded by the tests: PHPStan
 * reads the file without running it.
 */
const G = PHP_OS_FAMILY === 'Windows' ? CycleB::X : 0;

class CycleA
{
    public const Y = 1;
}

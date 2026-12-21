<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures\EnumInterfaces;

trait GivesTitle
{
    public function title(): string
    {
        return 'title';
    }
}

/** The trait implements the method of the interface: PHP accepts it. */
enum TitledByTrait implements Titled
{
    use GivesTitle;

    case A;
    case B;
}

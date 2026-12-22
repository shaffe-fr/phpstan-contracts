<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

/**
 * An enum of ten cases with a list of terminal ones: a false property has a counterexample among a hundred pairs.
 */
enum TerminalStage: string
{
    case Draft = 'draft';
    case Ordered = 'ordered';
    case Confirmed = 'confirmed';
    case Packed = 'packed';
    case Shipped = 'shipped';
    case InTransit = 'in_transit';
    case Returned = 'returned';
    case PartiallyDelivered = 'partially_delivered';
    case Delivered = 'delivered';
    case Archived = 'archived';

    /** @return list<self> */
    public static function terminalStates(): array
    {
        return [self::Returned, self::Delivered, self::Archived];
    }

    public function isTerminal(): bool
    {
        return in_array($this, self::terminalStates(), true);
    }

    public function progressRank(): int
    {
        return match ($this) {
            self::Draft => 0,
            self::Ordered => 1,
            self::Confirmed => 2,
            self::Packed => 3,
            self::Shipped => 4,
            self::InTransit => 5,
            self::Returned => 6,
            self::PartiallyDelivered => 7,
            self::Delivered => 8,
            self::Archived => 9,
        };
    }

    /** Returned is terminal, and ranks below PartiallyDelivered, which is not. */
    #[Ensures('$result')]
    public static function terminalOutranksBroken(self $a, self $b): bool
    {
        return !$a->isTerminal() || $b->isTerminal() || $a->progressRank() > $b->progressRank();
    }

    #[Ensures('$result')]
    public static function terminalOutranksExceptReturned(self $a, self $b): bool
    {
        return $a === self::Returned || !$a->isTerminal() || $b->isTerminal() || $a->progressRank() > $b->progressRank();
    }
}

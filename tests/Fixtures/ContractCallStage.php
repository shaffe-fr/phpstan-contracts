<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;
use PhpstanContracts\Attribute\Requires;
use PhpstanContracts\Attribute\Throws;

/**
 * Enum methods whose contracts call other methods of the enum.
 */
enum ContractCallStage: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function rank(): int
    {
        return match ($this) {
            self::Draft => 0,
            self::Sent => 1,
            self::Paid, self::Cancelled => 2,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Paid || $this === self::Cancelled;
    }

    public static function initial(): self
    {
        return self::Draft;
    }

    #[Ensures('implies($this->isFinal(), !$result)')]
    #[Ensures('implies($result, $to->rank() > $this->rank())')]
    public function canBecome(self $to): bool
    {
        return $this->rank() < $to->rank();
    }

    #[Ensures('implies($result, $to->rank() > $this->rank())')]
    public function canBecomeBroken(self $to): bool
    {
        return $this->rank() <= $to->rank();
    }

    #[Requires('!$this->isFinal()')]
    #[Ensures('$result->rank() === $this->rank() + 1')]
    public function next(): self
    {
        return match ($this) {
            self::Draft => self::Sent,
            self::Sent => self::Paid,
        };
    }

    #[Requires('$this === self::initial()')]
    #[Ensures('$result->isFinal()')]
    public function callsNextTwice(): self
    {
        $sent = $this->next();

        return $sent->next();
    }

    #[Ensures('$result->rank() >= 1')]
    public function violatesThePreconditionOfNext(): self
    {
        return $this->next();
    }

    #[Throws(\DomainException::class, when: '$this->isFinal()')]
    #[Ensures('$result === $this->rank()')]
    public function rankOfAnOpenOne(): int
    {
        if ($this === self::Paid || $this === self::Cancelled) {
            throw new \DomainException('final');
        }

        return $this === self::Draft ? 0 : 1;
    }

    #[Throws(\DomainException::class, when: '$this->isFinal()')]
    public function throwsTooRarely(): int
    {
        if ($this === self::Paid) {
            throw new \DomainException('final');
        }

        return 1;
    }

    #[Requires('$this->isFinal() && $this->rank() < 2')]
    public function contradictsItself(): int
    {
        return 1;
    }
}

<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Fixtures;

use PhpstanContracts\Attribute\Ensures;

/**
 * A counterexample prints only the properties of a wide row that the proof reads.
 */
final class WideRow
{
    /**
     * @param object{id: int, global_usage_limit: ?int<0, 1000>, customer_usage_limit: ?int<0, 1000>, label: string, is_active: int, allow_custom_price: int, starts_at: string} $code
     * @param int<0, 1000> $used
     */
    #[Ensures('implies($code->global_usage_limit !== null && $used >= $code->global_usage_limit, $result)')]
    public static function quotaReached(object $code, int $used): bool
    {
        return $code->global_usage_limit !== null && $used > $code->global_usage_limit;
    }
}
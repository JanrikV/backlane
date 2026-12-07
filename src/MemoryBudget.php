<?php

declare(strict_types=1);

namespace Backlane;

final class MemoryBudget
{
    public static function hasHeadroom(): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        return self::allows(memory_get_usage(true), $limit);
    }

    public static function allows(int $used, int $limit): bool
    {
        return $limit <= 0 || $used < $limit * 0.8;
    }
}

<?php

declare(strict_types=1);

namespace Backlane\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Backlane\MemoryBudget;

final class MemoryBudgetTest extends TestCase
{
    #[DataProvider('budgets')]
    public function testReservesHeadroom(int $used, int $limit, bool $expected): void
    {
        self::assertSame($expected, MemoryBudget::allows($used, $limit));
    }

    public static function budgets(): array
    {
        return [[79, 100, true], [80, 100, false], [120, 100, false], [1000, -1, true], [1000, 0, true]];
    }
}

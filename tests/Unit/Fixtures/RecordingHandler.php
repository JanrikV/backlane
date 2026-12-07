<?php

declare(strict_types=1);

namespace Backlane\Tests\Unit\Fixtures;

use Backlane\Handler;
use Backlane\Job;

final class RecordingHandler implements Handler
{
    /** @var list<array{array<array-key, mixed>, int}> */
    public static array $calls = [];

    public static int $instances = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function handle(array $data, Job $job): void
    {
        self::$calls[] = [$data, $job->id];
    }
}

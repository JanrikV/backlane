<?php

declare(strict_types=1);

namespace Backlane;

use InvalidArgumentException;
use Throwable;

final readonly class Worker
{
    public function __construct(private Store $store, private Registry $registry)
    {
    }

    public function run(string $queue = 'default', int $limit = 25, int $seconds = 20, int $lease = 300): int
    {
        Name::validate($queue);
        if ($limit < 1 || $limit > 1000 || $seconds < 1 || $seconds > 300 || $lease <= $seconds || $lease > 86400) {
            throw new InvalidArgumentException('Invalid worker limits; the lease must exceed the run budget.');
        }

        $started = hrtime(true);
        $processed = 0;
        $this->store->recover(time());

        while (
            $processed < $limit
            && (hrtime(true) - $started) / 1e9 < $seconds
            && MemoryBudget::hasHeadroom()
        ) {
            $job = $this->store->claim($queue, time(), $lease);
            if ($job === null) {
                break;
            }

            try {
                $this->registry->handle($job);
            } catch (Throwable) {
                // Exception messages may contain credentials or personal data.
                $now = time();
                $this->store->fail($job, $now, $now + self::retryDelay($job->attempts));
                $processed++;
                continue;
            }

            $this->store->complete($job, time());
            $processed++;
        }

        return $processed;
    }

    public static function retryDelay(int $attempt): int
    {
        return min(3600, 30 * (2 ** max(0, min(7, $attempt - 1))));
    }
}

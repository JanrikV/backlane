<?php

declare(strict_types=1);

namespace Backlane;

use InvalidArgumentException;

final readonly class Queue
{
    public const int MAX_BATCH = 1000;

    public function __construct(private Store $store, private Registry $registry)
    {
    }

    /** @param array<array-key, mixed> $payload */
    public function enqueue(
        string $type,
        array $payload = [],
        string $queue = 'default',
        int $delay = 0,
        int $maxAttempts = 3,
    ): int {
        $this->validate($type, $queue, $delay, $maxAttempts);

        return $this->store->insert($type, $queue, Payload::encode($payload), time() + $delay, $maxAttempts);
    }

    /**
     * Store many jobs of one type atomically. Returns the number of jobs stored.
     *
     * @param iterable<mixed> $payloads
     */
    public function enqueueMany(
        string $type,
        iterable $payloads,
        string $queue = 'default',
        int $delay = 0,
        int $maxAttempts = 3,
    ): int {
        $this->validate($type, $queue, $delay, $maxAttempts);

        // Encode everything first so an invalid payload stores nothing.
        $encoded = [];
        foreach ($payloads as $payload) {
            if (!is_array($payload)) {
                throw new InvalidArgumentException('Each payload must be an array.');
            }
            if (count($encoded) === self::MAX_BATCH) {
                throw new InvalidArgumentException('A batch may contain at most 1000 jobs.');
            }
            $encoded[] = Payload::encode($payload);
        }

        if ($encoded === []) {
            return 0;
        }

        return $this->store->insertMany($type, $queue, $encoded, time() + $delay, $maxAttempts);
    }

    private function validate(string $type, string $queue, int $delay, int $maxAttempts): void
    {
        Name::validate($type);
        Name::validate($queue);

        if (!$this->registry->has($type)) {
            throw new InvalidArgumentException('Register the job handler before enqueueing.');
        }

        if ($delay < 0 || $delay > 31536000 || $maxAttempts < 1 || $maxAttempts > 25) {
            throw new InvalidArgumentException('Delay must be 0 to 31536000 seconds and attempts 1 to 25.');
        }
    }
}

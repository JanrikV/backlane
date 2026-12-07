<?php

declare(strict_types=1);

namespace Backlane;

interface Store
{
    public function insert(string $type, string $queue, string $payload, int $availableAt, int $maxAttempts): int;

    /** @param non-empty-list<string> $payloads */
    public function insertMany(string $type, string $queue, array $payloads, int $availableAt, int $maxAttempts): int;

    public function claim(string $queue, int $now, int $leaseSeconds): ?Job;

    public function complete(Job $job, int $now): bool;

    public function fail(Job $job, int $now, int $retryAt): bool;

    public function recover(int $now): int;

    public function prune(int $before): int;
}

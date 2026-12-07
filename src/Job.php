<?php

declare(strict_types=1);

namespace Backlane;

final readonly class Job
{
    public function __construct(
        public int $id,
        public string $type,
        public string $queue,
        public string $payload,
        public int $attempts,
        public int $maxAttempts,
        public string $token,
    ) {
    }
}

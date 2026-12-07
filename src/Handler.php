<?php

declare(strict_types=1);

namespace Backlane;

/**
 * Class-based job handler. Implementations need a constructor without required
 * arguments; a fresh instance is created for each job.
 */
interface Handler
{
    /** @param array<array-key, mixed> $data */
    public function handle(array $data, Job $job): void;
}

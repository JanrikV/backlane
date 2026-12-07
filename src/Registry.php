<?php

declare(strict_types=1);

namespace Backlane;

use Closure;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

final class Registry
{
    /** @var array<string, Closure(array<array-key, mixed>, Job): void|class-string<Handler>> */
    private array $handlers = [];

    /** @param (callable(array<array-key, mixed>, Job): void)|class-string<Handler> $handler */
    public function register(string $type, callable|string $handler): void
    {
        Name::validate($type);
        if (isset($this->handlers[$type])) {
            throw new LogicException('Job handler already registered: ' . $type);
        }

        if (is_string($handler) && is_subclass_of($handler, Handler::class)) {
            // Instantiated only when a job of this type runs.
            $this->handlers[$type] = $handler;
            return;
        }

        if (!is_callable($handler)) {
            throw new InvalidArgumentException('Handlers must be callable or implement ' . Handler::class . '.');
        }

        $this->handlers[$type] = Closure::fromCallable($handler);
    }

    public function has(string $type): bool
    {
        return isset($this->handlers[$type]);
    }

    public function handle(Job $job): void
    {
        $handler = $this->handlers[$job->type] ?? throw new UnexpectedValueException('Unknown job type.');
        $data = Payload::decode($job->payload);

        if (is_string($handler)) {
            (new $handler())->handle($data, $job);
            return;
        }

        $handler($data, $job);
    }
}

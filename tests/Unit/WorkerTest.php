<?php

declare(strict_types=1);

namespace Backlane\Tests;

use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Backlane\Job;
use Backlane\Registry;
use Backlane\Store;
use Backlane\Worker;
use RuntimeException;

final class WorkerTest extends TestCase
{
    private function job(string $type = 'example', string $payload = '{"id":42}', int $attempts = 1): Job
    {
        return new Job(1, $type, 'default', $payload, $attempts, 3, 'token');
    }

    public function testEmptyQueueStopsAfterOneClaim(): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::once())->method('recover');
        $store->expects(self::once())->method('claim')->willReturn(null);
        self::assertSame(0, (new Worker($store, new Registry()))->run());
    }

    public function testSuccessfulJobIsAcknowledged(): void
    {
        $job = $this->job();
        $registry = new Registry();
        $seen = null;
        $registry->register('example', static function (array $data, Job $context) use (&$seen): void {
            $seen = [$data, $context->id];
        });
        $store = $this->createMock(Store::class);
        $store->method('claim')->willReturnOnConsecutiveCalls($job, null);
        $store->expects(self::once())->method('complete')->with($job, self::isInt())->willReturn(true);
        $store->expects(self::never())->method('fail');
        self::assertSame(1, (new Worker($store, $registry))->run());
        self::assertSame([['id' => 42], 1], $seen);
    }

    public function testThrowableIsRetriedAndLaterJobsStillRun(): void
    {
        $job = $this->job();
        $registry = new Registry();
        $registry->register('example', static function (): void {
            throw new Error('secret credentials');
        });
        $store = $this->createMock(Store::class);
        $store->method('claim')->willReturnOnConsecutiveCalls($job, $job, null);
        $store->expects(self::exactly(2))->method('fail')->with(
            $job,
            self::isInt(),
            self::callback(static fn (int $retryAt): bool => abs($retryAt - time() - 30) <= 1),
        )->willReturn(true);
        $store->expects(self::never())->method('complete');
        self::assertSame(2, (new Worker($store, $registry))->run());
    }

    public function testMissingHandlerConsumesAttemptWithoutExecutingAnything(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('claim')->willReturnOnConsecutiveCalls($this->job('missing'), null);
        $store->expects(self::once())->method('fail')->willReturn(true);
        self::assertSame(1, (new Worker($store, new Registry()))->run());
    }

    public function testCorruptPayloadFailsSafely(): void
    {
        $registry = new Registry();
        $registry->register('example', static function (): void {
            self::fail('The handler must not run.');
        });
        $store = $this->createMock(Store::class);
        $store->method('claim')->willReturnOnConsecutiveCalls($this->job(payload: '{'), null);
        $store->expects(self::once())->method('fail')->willReturn(true);
        self::assertSame(1, (new Worker($store, $registry))->run());
    }

    public function testBatchLimitIsEnforced(): void
    {
        $registry = new Registry();
        $registry->register('example', static function (): void {
        });
        $store = $this->createMock(Store::class);
        $store->expects(self::exactly(2))->method('claim')->willReturn($this->job());
        $store->method('complete')->willReturn(true);
        self::assertSame(2, (new Worker($store, $registry))->run(limit: 2));
    }

    public function testStorageFailuresAreNotMistakenForHandlerFailures(): void
    {
        $registry = new Registry();
        $registry->register('example', static function (): void {
        });
        $store = $this->createMock(Store::class);
        $store->method('claim')->willReturn($this->job());
        $store->method('complete')->willThrowException(new RuntimeException('database unavailable'));
        $store->expects(self::never())->method('fail');
        $this->expectException(RuntimeException::class);
        (new Worker($store, $registry))->run();
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidLimitsAreRejected(int $limit, int $seconds, int $lease): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::never())->method('recover');
        $this->expectException(InvalidArgumentException::class);
        (new Worker($store, new Registry()))->run(limit: $limit, seconds: $seconds, lease: $lease);
    }

    public static function invalidLimits(): array
    {
        return [[0, 20, 300], [1001, 20, 300], [25, 0, 300], [25, 301, 500], [25, 20, 20], [25, 20, 86401]];
    }

    #[DataProvider('retryDelays')]
    public function testBackoffIsBounded(int $attempt, int $expected): void
    {
        self::assertSame($expected, Worker::retryDelay($attempt));
    }

    public static function retryDelays(): array
    {
        return [[1, 30], [2, 60], [3, 120], [7, 1920], [8, 3600], [25, 3600], [PHP_INT_MAX, 3600]];
    }
}

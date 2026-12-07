<?php

declare(strict_types=1);

namespace Backlane\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Backlane\Name;
use Backlane\Queue;
use Backlane\Registry;
use Backlane\Store;

final class QueueTest extends TestCase
{
    public function testDispatchStoresEncodedDataAndOptions(): void
    {
        $store = $this->createMock(Store::class);
        $registry = new Registry();
        $registry->register('mail.send', static function (): void {
        });
        $before = time() + 60;
        $store->expects(self::once())->method('insert')->with(
            'mail.send',
            'emails',
            '{"id":42}',
            self::callback(static fn (int $time): bool => $time >= $before && $time <= $before + 1),
            5,
        )->willReturn(123);

        self::assertSame(123, (new Queue($store, $registry))->enqueue('mail.send', ['id' => 42], 'emails', 60, 5));
    }

    public function testUnknownHandlersAreRejectedBeforeStorage(): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::never())->method('insert');
        $this->expectException(InvalidArgumentException::class);
        (new Queue($store, new Registry()))->enqueue('unknown');
    }

    public function testDuplicateRegistrationIsRejected(): void
    {
        $registry = new Registry();
        $handler = static function (): void {
        };
        $registry->register('example', $handler);
        $this->expectException(LogicException::class);
        $registry->register('example', $handler);
    }

    public function testEnqueueManyStoresEveryPayloadInOneCall(): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::once())->method('insertMany')->with(
            'example',
            'imports',
            ['{"offset":0}', '{"offset":100}'],
            self::isInt(),
            3,
        )->willReturn(2);

        $count = (new Queue($store, $this->registry()))->enqueueMany(
            'example',
            [['offset' => 0], ['offset' => 100]],
            'imports',
        );
        self::assertSame(2, $count);
    }

    public function testEmptyBatchStoresNothing(): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::never())->method('insertMany');
        self::assertSame(0, (new Queue($store, $this->registry()))->enqueueMany('example', []));
    }

    #[DataProvider('invalidBatches')]
    public function testInvalidBatchesNeverReachStorage(callable $payloads): void
    {
        $store = $this->createMock(Store::class);
        $store->expects(self::never())->method('insertMany');
        $this->expectException(InvalidArgumentException::class);
        (new Queue($store, $this->registry()))->enqueueMany('example', $payloads());
    }

    public static function invalidBatches(): array
    {
        return [
            'not an array' => [static fn (): array => [['ok' => 1], 'text']],
            'too large' => [static fn (): array => array_fill(0, Queue::MAX_BATCH + 1, [])],
            'invalid payload' => [static fn (): array => [['ok' => 1], [new \stdClass()]]],
        ];
    }

    private function registry(): Registry
    {
        $registry = new Registry();
        $registry->register('example', static function (): void {
        });
        return $registry;
    }

    #[DataProvider('invalidNames')]
    public function testNamesAreRestricted(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        Name::validate($name);
    }

    public static function invalidNames(): array
    {
        return [[''], ['Uppercase'], ['../file'], ['a b'], ["a\n"], ['ä'], [str_repeat('a', 65)], ["a' OR 1=1"]];
    }

    public function testLongestAllowedName(): void
    {
        $name = str_repeat('a', 64);
        self::assertSame($name, Name::validate($name));
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsNeverReachStorage(int $delay, int $attempts): void
    {
        $registry = new Registry();
        $registry->register('example', static function (): void {
        });
        $store = $this->createMock(Store::class);
        $store->expects(self::never())->method('insert');
        $this->expectException(InvalidArgumentException::class);
        (new Queue($store, $registry))->enqueue('example', delay: $delay, maxAttempts: $attempts);
    }

    public static function invalidOptions(): array
    {
        return [[-1, 3], [31536001, 3], [0, 0], [0, 26]];
    }
}

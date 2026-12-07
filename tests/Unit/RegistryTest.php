<?php

declare(strict_types=1);

namespace Backlane\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Backlane\Job;
use Backlane\Registry;
use Backlane\Tests\Unit\Fixtures\RecordingHandler;
use stdClass;

final class RegistryTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingHandler::$calls = [];
        RecordingHandler::$instances = 0;
    }

    public function testClassHandlerIsInstantiatedOnlyWhenAJobRuns(): void
    {
        $registry = new Registry();
        $registry->register('example', RecordingHandler::class);
        self::assertTrue($registry->has('example'));
        self::assertSame(0, RecordingHandler::$instances);

        $registry->handle(new Job(7, 'example', 'default', '{"id":42}', 1, 3, 'token'));
        $registry->handle(new Job(8, 'example', 'default', '[]', 1, 3, 'token'));

        self::assertSame(2, RecordingHandler::$instances);
        self::assertSame([[['id' => 42], 7], [[], 8]], RecordingHandler::$calls);
    }

    public function testClassesWithoutTheHandlerInterfaceAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Registry())->register('example', stdClass::class);
    }

    public function testUnknownStringsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Registry())->register('example', 'Backlane\\Missing\\Handler');
    }

    public function testCallableStringsAreAccepted(): void
    {
        $registry = new Registry();
        $registry->register('example', 'is_array');
        self::assertTrue($registry->has('example'));
    }
}

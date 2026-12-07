<?php

declare(strict_types=1);

namespace Backlane\Tests;

use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Backlane\Payload;
use stdClass;

final class PayloadTest extends TestCase
{
    public function testRoundTripPreservesJsonTypes(): void
    {
        $data = ['name' => 'Hyvää päivää', 'values' => [1, 1.0, false, null, ['a' => true]]];
        self::assertSame($data, Payload::decode(Payload::encode($data)));
    }

    public function testObjectsAreRejectedWithoutInvokingSerialization(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Payload::encode(['nested' => [new stdClass()]]);
    }

    public function testResourcesAreRejected(): void
    {
        $stream = fopen('php://memory', 'r');
        try {
            $this->expectException(InvalidArgumentException::class);
            Payload::encode([$stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testMaximumSizeIsAccepted(): void
    {
        self::assertSame(65536, strlen(Payload::encode([str_repeat('x', 65532)])));
    }

    public function testOversizedPayloadIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Payload::encode([str_repeat('x', 65533)]);
    }

    public function testOversizedStoredPayloadIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Payload::decode(str_repeat(' ', 65537));
    }

    public function testRecursiveArraysAreRejected(): void
    {
        $data = [];
        $data['self'] = &$data;
        $this->expectException(InvalidArgumentException::class);
        Payload::encode($data);
    }

    #[DataProvider('invalidJson')]
    public function testInvalidStoredDataIsRejected(string $json): void
    {
        $this->expectException(JsonException::class);
        Payload::decode($json);
    }

    public static function invalidJson(): array
    {
        return [['{'], ['null'], ['"string"'], ['12'], ['[NaN]']];
    }

    public function testInvalidUtf8IsRejected(): void
    {
        $this->expectException(JsonException::class);
        Payload::encode(["\xB1"]);
    }

    public function testNonFiniteNumbersAreRejected(): void
    {
        $this->expectException(JsonException::class);
        Payload::encode([INF]);
    }
}

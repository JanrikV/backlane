<?php

declare(strict_types=1);

namespace Backlane;

use InvalidArgumentException;
use JsonException;

final class Payload
{
    public const int MAX_BYTES = 65536;

    /** @param array<array-key, mixed> $data */
    public static function encode(array $data): string
    {
        self::validate($data);
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 32);

        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Payload exceeds 64 KiB.');
        }

        return $json;
    }

    /** @return array<array-key, mixed> */
    public static function decode(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Payload exceeds 64 KiB.');
        }

        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new JsonException('Payload must decode to an array.');
        }

        self::validate($data);
        return $data;
    }

    private static function validate(mixed $value, int $depth = 0): void
    {
        if ($depth > 30) {
            throw new InvalidArgumentException('Payload nesting exceeds 30 levels.');
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                self::validate($item, $depth + 1);
            }
            return;
        }

        if (!is_null($value) && !is_scalar($value)) {
            throw new InvalidArgumentException('Payloads may contain only arrays, scalars and null.');
        }
    }
}

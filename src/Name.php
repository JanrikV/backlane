<?php

declare(strict_types=1);

namespace Backlane;

use InvalidArgumentException;

final class Name
{
    public static function validate(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $name)) {
            throw new InvalidArgumentException('Names must be lowercase ASCII slugs of 1 to 64 characters.');
        }

        return $name;
    }
}

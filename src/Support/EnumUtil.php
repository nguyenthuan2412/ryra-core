<?php

namespace Ryra\Core\Support;

trait EnumUtil
{
    public static function in(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        try {
            return static::tryFrom($value) !== null;
        } catch (\TypeError) {
            // For example a word for an int enum, or an array
            return false;
        }
    }

    public static function keyExists(string $key): bool
    {
        return in_array($key, static::keys());
    }

    public static function values(): array
    {
        return array_column(static::cases(), 'value');
    }

    public static function keys(): array
    {
        return array_column(static::cases(), 'name');
    }

    public static function toArray(): array
    {
        return array_combine(static::keys(), static::values());
    }

    public static function search(mixed $value, $strict = false): string|false
    {
        // A string is always a value, even when a function has that name ("date")
        if (is_string($value) || !is_callable($value)) {
            if ($strict) {
                $value = fn ($item) => $item === $value;
            } else {
                $value = fn ($item) => $item == $value;
            }
        }

        foreach (static::cases() as $case) {
            if ($value($case->value, $case->name)) {
                return $case->name;
            }
        }

        return false;
    }

    public static function toJson(): string
    {
        return json_encode(static::toArray());
    }
}
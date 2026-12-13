<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Support;

/**
 * Tiny string helper. Kept intentionally allocation-light because it runs
 * during model metadata compilation and column name resolution.
 */
final class Str
{
    public static function snake(string $value): string
    {
        $value = preg_replace('/([a-z\d])([A-Z])/', '$1_$2', $value) ?? $value;
        $value = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $value) ?? $value;

        return strtolower($value);
    }

    public static function studly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value)));
    }

    public static function camel(string $value): string
    {
        return lcfirst(self::studly($value));
    }

    public static function plural(string $value): string
    {
        $lower = strtolower($value);

        if (preg_match('/(s|x|z|ch|sh)$/', $lower)) {
            return $value.'es';
        }

        if (str_ends_with($lower, 'y') && !preg_match('/[aeiou]y$/', $lower)) {
            return substr($value, 0, -1).'ies';
        }

        if (str_ends_with($lower, 'fe')) {
            return substr($value, 0, -2).'ves';
        }

        if (str_ends_with($lower, 'f')) {
            return substr($value, 0, -1).'ves';
        }

        return $value.'s';
    }

    public static function tableize(string $class): string
    {
        return self::plural(self::snake(self::classBasename($class)));
    }

    public static function classBasename(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    public static function unqualify(string $column): string
    {
        $pos = strrpos($column, '.');

        return $pos === false ? $column : substr($column, $pos + 1);
    }
}

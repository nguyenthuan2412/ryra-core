<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Support;

use Countable;
use Ryra\Core\Support\Str as BaseStr;

/**
 * String helper for the ORM: everything from Support\Str, plus the naming
 * rules that model metadata (table names, foreign keys) depends on.
 *
 * snake() and plural() are overridden on purpose: the ORM's table / column
 * names were generated with these rules, so switching to the generic
 * Support\Str versions would rename existing tables (e.g. SMSLog would map
 * to "s_m_s_logs" instead of "sms_logs").
 */
final class Str extends BaseStr
{
    /**
     * Acronym-aware snake case: "APIResponse" -> "api_response",
     * "userID" -> "user_id".
     */
    public static function snake(string $value, string $delimiter = '_'): string
    {
        $value = preg_replace('/([a-z\d])([A-Z])/', '$1'.$delimiter.'$2', $value) ?? $value;
        $value = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1'.$delimiter.'$2', $value) ?? $value;

        return strtolower($value);
    }

    /**
     * Rule-based English plural used for table names. Like Support\Str, a
     * count of 1 returns the value unchanged.
     */
    public static function plural(string $value, int|array|Countable $count = 2): string
    {
        $count = is_int($count) ? $count : count($count);

        if (abs($count) === 1) {
            return $value;
        }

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

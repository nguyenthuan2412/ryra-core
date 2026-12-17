<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

use InvalidArgumentException;

/**
 * Whitelist of comparison operators accepted by the query builder.
 *
 * Operators are written into the SQL as-is (values are always bound), so an
 * operator taken from user input would otherwise be an injection vector. Only
 * these fixed tokens are accepted; whether the engine supports a given one
 * (e.g. "ilike" outside PostgreSQL) is left to the server.
 */
final class Operators
{
    /** @var array<string, true> */
    private const ALLOWED = [
        '=' => true, '<' => true, '>' => true, '<=' => true, '>=' => true, '<>' => true, '!=' => true,
        '<=>' => true,
        'like' => true, 'not like' => true, 'like binary' => true,
        'ilike' => true, 'not ilike' => true,
        'rlike' => true, 'not rlike' => true, 'regexp' => true, 'not regexp' => true,
        'similar to' => true, 'not similar to' => true,
        '~' => true, '~*' => true, '!~' => true, '!~*' => true,
        '&' => true, '|' => true, '^' => true, '<<' => true, '>>' => true, '&~' => true,
        '@>' => true, '<@' => true, '&&' => true,
        'is' => true, 'is not' => true,
    ];

    /**
     * Normalise an operator (lower case, single spaces) and reject unknown ones.
     *
     * @throws InvalidArgumentException
     */
    public static function validate(mixed $operator): string
    {
        if (!is_string($operator)) {
            throw new InvalidArgumentException('Illegal operator: operators must be strings.');
        }

        $normalized = strtolower(trim(preg_replace('/\s+/', ' ', $operator) ?? ''));

        if (!isset(self::ALLOWED[$normalized])) {
            throw new InvalidArgumentException('Illegal operator ['.$operator.'].');
        }

        return $normalized;
    }

    public static function isValid(mixed $operator): bool
    {
        if (!is_string($operator)) {
            return false;
        }

        return isset(self::ALLOWED[strtolower(trim(preg_replace('/\s+/', ' ', $operator) ?? ''))]);
    }
}

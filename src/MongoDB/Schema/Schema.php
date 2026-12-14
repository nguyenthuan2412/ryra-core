<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Schema;

use AsyncMongo\BSON\UTCDateTime;
use DateTimeInterface;
use InvalidArgumentException;
use Ryra\Core\MongoDB\Support\Bson;
use stdClass;

/**
 * Mongoose-like schema normalizer, caster and validator helper.
 *
 * Supported types: string, int/integer, float/number, bool/boolean, date,
 * objectId, array, object/document/map and mixed/any. A type may be an array
 * of allowed types, for example ['string', 'null'].
 */
final class Schema
{
    private const TYPE_ALIASES = [
        'str' => 'string',
        'string' => 'string',
        'int' => 'int',
        'integer' => 'int',
        'float' => 'float',
        'double' => 'float',
        'number' => 'float',
        'bool' => 'bool',
        'boolean' => 'bool',
        'date' => 'date',
        'datetime' => 'date',
        'array' => 'array',
        'list' => 'array',
        'object' => 'object',
        'document' => 'object',
        'map' => 'object',
        'dict' => 'object',
        'objectid' => 'objectId',
        'oid' => 'objectId',
        'mixed' => 'mixed',
        'any' => 'mixed',
        'null' => 'null',
    ];

    /**
     * @param array<string, mixed> $definition
     * @return array<string, array<string, mixed>>
     */
    public static function normalizeDefinition(array $definition): array
    {
        $normalized = [];

        foreach ($definition as $field => $rule) {
            if (!is_string($field) || $field === '') {
                throw new InvalidArgumentException('Schema field names must be non-empty strings.');
            }

            $normalized[$field] = self::normalizeRule($rule, $field);
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    public static function normalizeRule(mixed $rule, string $field = 'field'): array
    {
        if (is_string($rule)) {
            $rule = ['type' => $rule];
        }

        if (!is_array($rule)) {
            throw new InvalidArgumentException("Invalid schema rule for [{$field}].");
        }

        $normalized = $rule;

        if (!array_key_exists('type', $normalized)) {
            if (isset($normalized['schema']) || isset($normalized['properties'])) {
                $normalized['type'] = 'object';
            } elseif (isset($normalized['items'])) {
                $normalized['type'] = 'array';
            } else {
                $normalized['type'] = 'mixed';
            }
        }

        $normalized['type'] = self::normalizeType($normalized['type'], $field);

        if (isset($normalized['properties']) && is_array($normalized['properties'])) {
            $normalized['schema'] = $normalized['properties'];
            unset($normalized['properties']);
        }

        if (isset($normalized['schema']) && is_array($normalized['schema'])) {
            $normalized['schema'] = self::normalizeDefinition($normalized['schema']);
        }

        if (array_key_exists('items', $normalized)) {
            $items = $normalized['items'];

            if (is_array($items) && array_is_list($items) && isset($items[0]) && is_array($items[0])) {
                $items = $items[0];
            }

            $normalized['items'] = self::normalizeRule($items, $field.'.items');
        }

        return $normalized;
    }

    public static function normalizeType(mixed $type, string $field = 'field'): string|array
    {
        if (is_array($type)) {
            if ($type === []) {
                throw new InvalidArgumentException("Schema type for [{$field}] cannot be empty.");
            }

            return array_values(array_map(static fn (mixed $item): string => self::normalizeSingleType($item, $field), $type));
        }

        return self::normalizeSingleType($type, $field);
    }

    private static function normalizeSingleType(mixed $type, string $field): string
    {
        if (!is_string($type)) {
            throw new InvalidArgumentException("Schema type for [{$field}] must be a string.");
        }

        $key = strtolower(trim($type));

        if (!isset(self::TYPE_ALIASES[$key])) {
            throw new InvalidArgumentException("Unsupported schema type [{$type}] for [{$field}].");
        }

        return self::TYPE_ALIASES[$key];
    }

    public static function typeMatches(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'int' => is_int($value),
            'float' => is_float($value) || is_int($value),
            'bool' => is_bool($value),
            'date' => Bson::isDateObject($value),
            'objectId' => Bson::isObjectId($value) || Bson::isObjectIdString($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'null' => $value === null,
            'mixed' => true,
            default => false,
        };
    }

    public static function castValue(mixed $value, array $rule): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = $rule['type'] ?? 'mixed';

        if (is_array($type)) {
            if (in_array('null', $type, true) && $value === null) {
                return null;
            }

            foreach ($type as $candidate) {
                $candidateRule = $rule;
                $candidateRule['type'] = $candidate;
                $cast = self::castValue($value, $candidateRule);

                if (self::typeMatches($cast, $candidate)) {
                    return $cast;
                }
            }

            return $value;
        }

        return match ($type) {
            'string' => self::castString($value),
            'int' => self::castInt($value),
            'float' => self::castFloat($value),
            'bool' => self::castBool($value),
            'date' => Bson::toDateTime($value) ?? $value,
            'objectId' => Bson::isObjectIdString($value) || is_int($value) ? Bson::objectId($value) : $value,
            'array' => self::castArray($value, $rule),
            'object' => self::castObject($value, $rule),
            default => $value,
        };
    }

    private static function castString(mixed $value): mixed
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return $value;
    }

    private static function castInt(mixed $value): mixed
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && floor($value) === $value && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_bool($value)) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return $value;
    }

    private static function castFloat(mixed $value): mixed
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        if (is_bool($value)) {
            return (float) (int) $value;
        }

        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        return $value;
    }

    private static function castBool(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            if ((int) $value === $value) {
                return (bool) $value;
            }

            return $value;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'true', '1', 'yes', 'on' => true,
                'false', '0', 'no', 'off', '' => false,
                default => $value,
            };
        }

        return $value;
    }

    private static function castArray(mixed $value, array $rule): mixed
    {
        if (!is_array($value) || !array_is_list($value)) {
            return $value;
        }

        if (!isset($rule['items']) || !is_array($rule['items'])) {
            return $value;
        }

        $items = [];

        foreach ($value as $item) {
            $items[] = self::castValue($item, $rule['items']);
        }

        return $items;
    }

    private static function castObject(mixed $value, array $rule): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif ($value instanceof \ArrayObject) {
            $value = $value->getArrayCopy();
        }

        if (!is_array($value)) {
            return $value;
        }

        $schema = $rule['schema'] ?? null;

        if (!is_array($schema)) {
            return $value;
        }

        foreach ($schema as $field => $subRule) {
            if (array_key_exists($field, $value)) {
                $value[$field] = self::castValue($value[$field], $subRule);
            }
        }

        return $value;
    }

    /**
     * Convert PHP domain values to BSON-friendly values for writes/filters.
     */
    public static function toBsonValue(mixed $value, ?array $rule = null): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = $rule['type'] ?? null;

        if (is_array($type)) {
            foreach ($type as $candidate) {
                if ($candidate !== 'null' && self::typeMatches($value, $candidate)) {
                    $rule['type'] = $candidate;
                    $type = $candidate;
                    break;
                }
            }
        }

        if ($type === 'date' || $value instanceof DateTimeInterface || $value instanceof UTCDateTime) {
            return Bson::toBsonDate($value);
        }

        if ($type === 'objectId') {
            return Bson::objectId($value);
        }

        if (is_array($value)) {
            if ($type === 'array' && isset($rule['items']) && is_array($rule['items'])) {
                $result = [];

                foreach ($value as $item) {
                    $result[] = self::toBsonValue($item, $rule['items']);
                }

                return $result;
            }

            $schema = $type === 'object' && isset($rule['schema']) && is_array($rule['schema'])
                ? $rule['schema']
                : null;

            $result = [];

            foreach ($value as $key => $item) {
                if ($schema !== null && isset($schema[$key])) {
                    $result[$key] = self::toBsonValue($item, $schema[$key]);
                } else {
                    $result[$key] = self::toBsonValue($item);
                }
            }

            return $result;
        }

        return $value;
    }

    /**
     * Resolve the schema rule for a dotted path, including array indexes and
     * Mongo positional operators such as "$", "$[]" and "$[item]".
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    public static function resolveRule(array $schema, string $path): ?array
    {
        $segments = explode('.', $path);
        $first = array_shift($segments);

        if ($first === null || !isset($schema[$first]) || !is_array($schema[$first])) {
            return null;
        }

        $rule = $schema[$first];
        $index = 0;
        $count = count($segments);

        while ($index < $count) {
            $segment = $segments[$index];
            $type = $rule['type'] ?? 'mixed';

            if ($type === 'array' || (is_array($type) && in_array('array', $type, true))) {
                if (!isset($rule['items']) || !is_array($rule['items'])) {
                    return null;
                }

                $rule = $rule['items'];
                $type = $rule['type'] ?? 'mixed';

                if (self::isArrayIndexSegment($segment)) {
                    $index++;
                    continue;
                }
            }

            if ($type === 'mixed') {
                return ['type' => 'mixed'];
            }

            if ($type === 'object' || (is_array($type) && in_array('object', $type, true))) {
                $schema = $rule['schema'] ?? null;

                if (!is_array($schema) || !isset($schema[$segment]) || !is_array($schema[$segment])) {
                    return null;
                }

                $rule = $schema[$segment];
                $index++;
                continue;
            }

            return null;
        }

        return $rule;
    }

    private static function isArrayIndexSegment(string $segment): bool
    {
        return $segment === '$'
            || ctype_digit($segment)
            || (str_starts_with($segment, '$[') && str_ends_with($segment, ']'));
    }

    /**
     * Remove fields that are not declared in the schema when strict mode is on.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function filterStrictDocument(array $document, array $schema, bool $strict): array
    {
        if (!$strict) {
            return $document;
        }

        $filtered = [];

        foreach ($document as $field => $value) {
            $rule = $schema[$field] ?? null;

            if (!is_array($rule)) {
                continue;
            }

            $filtered[$field] = self::filterStrictValue($value, $rule);
        }

        return $filtered;
    }

    private static function filterStrictValue(mixed $value, array $rule): mixed
    {
        $type = $rule['type'] ?? 'mixed';

        if (is_array($type) && count($type) === 1) {
            $type = $type[0];
        }

        if ($type === 'object' && isset($rule['schema']) && is_array($rule['schema']) && is_array($value)) {
            return self::filterStrictDocument($value, $rule['schema'], true);
        }

        if ($type === 'array' && isset($rule['items']) && is_array($rule['items']) && is_array($value)) {
            $itemRule = $rule['items'];
            $itemType = $itemRule['type'] ?? 'mixed';

            if ($itemType === 'object' && isset($itemRule['schema']) && is_array($itemRule['schema'])) {
                $result = [];

                foreach ($value as $item) {
                    $result[] = is_array($item)
                        ? self::filterStrictDocument($item, $itemRule['schema'], true)
                        : $item;
                }

                return $result;
            }
        }

        return $value;
    }
}

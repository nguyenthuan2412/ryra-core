<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB\Support;

use AsyncMongo\BSON\ObjectId;
use AsyncMongo\BSON\UTCDateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use stdClass;
use Traversable;

/**
 * BSON helpers built on the async-mongo extension (AsyncMongo\*).
 */
final class Bson
{
    public static function isObjectId(mixed $value): bool
    {
        return $value instanceof ObjectId;
    }

    public static function isObjectIdString(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-fA-F0-9]{24}$/', $value) === 1;
    }

    public static function objectId(mixed $value): mixed
    {
        if ($value === null || $value instanceof ObjectId) {
            return $value;
        }

        if (self::isObjectIdString($value) || is_string($value) || is_int($value)) {
            try {
                return new ObjectId($value);
            } catch (\Throwable) {
                return $value;
            }
        }

        return $value;
    }

    public static function isDateObject(mixed $value): bool
    {
        return $value instanceof DateTimeInterface || $value instanceof UTCDateTime;
    }

    public static function toDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if ($value instanceof UTCDateTime) {
            return DateTimeImmutable::createFromInterface($value->toDateTime());
        }

        if (is_int($value) || is_float($value)) {
            $seconds = abs($value) >= 1_000_000_000_000 ? $value / 1000 : $value;

            return (new DateTimeImmutable('@'.(int) $seconds))
                ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public static function toBsonDate(mixed $value): mixed
    {
        $date = self::toDateTime($value);

        if ($date === null) {
            return $value;
        }

        if ($value instanceof UTCDateTime) {
            return $value;
        }

        $millis = ((int) $date->format('U')) * 1000 + (int) floor(((int) $date->format('u')) / 1000);

        return new UTCDateTime($millis);
    }

    /**
     * Convert documents/cursors to plain PHP arrays while preserving BSON
     * scalar objects such as ObjectId and UTCDateTime.
     */
    public static function toArray(mixed $value): mixed
    {
        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = self::toArray($item);
            }

            return $result;
        }

        if ($value instanceof stdClass) {
            return self::toArray(get_object_vars($value));
        }

        if ($value instanceof Traversable) {
            return self::toArray(iterator_to_array($value));
        }

        if (is_object($value) && method_exists($value, 'getArrayCopy')) {
            return self::toArray($value->getArrayCopy());
        }

        return $value;
    }

    public static function resultValue(object $result, string $method, mixed $default = null): mixed
    {
        return method_exists($result, $method) ? $result->{$method}() : $default;
    }
}

<?php

namespace Ryra\Core\Messenger\Transport\Database;

use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Support\PortableTable;

/**
 * Schema of the database transport ("jobs" and "failed_jobs"), created on
 * first use on MySQL, PostgreSQL or SQLite.
 *
 * Times are Unix timestamps so comparisons are plain integer comparisons on
 * every engine.
 */
final class JobTables
{
    public const JOBS = 'jobs';

    public const FAILED = 'failed_jobs';

    /**
     * Serialized messages may contain NUL bytes (PHP serialize() of objects
     * with private properties), which PostgreSQL TEXT rejects: store base64.
     */
    public static function encode(string $payload): string
    {
        return base64_encode($payload);
    }

    public static function decode(string $payload): string
    {
        $decoded = base64_decode($payload, true);

        if ($decoded === false) {
            throw new \UnexpectedValueException('Corrupted job payload.');
        }

        return $decoded;
    }

    public static function ensure(Connection $connection): void
    {
        PortableTable::ensure($connection, self::JOBS, [
            'id' => 'id',
            'queue' => 'string:191',
            'body' => 'text',
            'headers' => 'text|nullable',
            'attempts' => 'int|default:0',
            'reserved_at' => 'bigint|nullable',
            'available_at' => 'bigint',
            'created_at' => 'bigint',
        ], indexes: [['queue', 'available_at']]);

        PortableTable::ensure($connection, self::FAILED, [
            'id' => 'id',
            'queue' => 'string:191',
            'body' => 'text',
            'headers' => 'text|nullable',
            'failed_at' => 'bigint',
        ]);
    }
}

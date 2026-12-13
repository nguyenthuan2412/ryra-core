<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use RuntimeException;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Database\Query\Expression;

/**
 * Static connection manager / facade.
 *
 * DB::configure([
 *     'default' => 'mysql',
 *     'mysql'   => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'app', ...],
 * ]);
 *
 * DB::table('users')->where('active', 1)->get();
 */
final class DB
{
    /** @var array<string, array<string, mixed>> */
    private static array $configs = [];

    /** @var array<string, Connection> */
    private static array $connections = [];

    private static ?string $default = null;

    /**
     * Register a named connection.
     *
     * @param array<string, mixed> $config
     */
    public static function addConnection(string $name, array $config, bool $default = false): void
    {
        self::$configs[$name] = $config;
        self::$connections[$name] = new Connection(['name' => $name] + $config);

        if ($default || self::$default === null) {
            self::$default = $name;
        }
    }

    /**
     * Configure several connections at once.
     *
     * @param array<string, array<string, mixed>> $configs
     */
    public static function configure(array $configs, ?string $default = null): void
    {
        foreach ($configs as $name => $config) {
            if ($name === 'default' && is_string($config)) {
                continue;
            }

            self::addConnection($name, $config);
        }

        if ($default !== null) {
            self::$default = $default;
        }
    }

    public static function setDefault(string $name): void
    {
        self::$default = $name;
    }

    public static function getDefault(): ?string
    {
        return self::$default;
    }

    public static function connection(?string $name = null): Connection
    {
        $name ??= self::$default;

        if ($name === null) {
            $name = array_key_first(self::$configs);
        }

        if ($name === null) {
            throw new RuntimeException('No database connection has been configured.');
        }

        if (!isset(self::$connections[$name])) {
            if (!isset(self::$configs[$name])) {
                throw new RuntimeException('Database connection ['.$name.'] is not configured.');
            }

            self::$connections[$name] = new Connection(['name' => $name] + self::$configs[$name]);
        }

        return self::$connections[$name];
    }

    public static function table(string $table, ?string $connection = null): Builder
    {
        return self::connection($connection)->table($table);
    }

    public static function raw(string $value): Expression
    {
        return new Expression($value);
    }

    public static function transaction(callable $callback, ?string $connection = null): mixed
    {
        return self::connection($connection)->transaction($callback);
    }

    public static function purge(?string $name = null): void
    {
        if ($name === null) {
            foreach (self::$connections as $connection) {
                $connection->disconnect();
            }

            self::$connections = [];

            return;
        }

        if (isset(self::$connections[$name])) {
            self::$connections[$name]->disconnect();
            unset(self::$connections[$name]);
        }
    }

    public static function __callStatic(string $method, array $parameters): mixed
    {
        return self::connection()->{$method}(...$parameters);
    }
}

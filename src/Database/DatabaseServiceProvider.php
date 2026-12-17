<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Ryra\Core\Container\ServiceProvider;
use Ryra\Core\Contracts\Database\Connection as ConnectionContract;
use Ryra\Core\Contracts\Database\ConnectionManager;

class DatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // "database": the connection manager. It holds no connection itself
        // (every call goes through DB::connection()), so one shared instance
        // is coroutine-safe:
        //   $app->get('database')->getConnection('reporting')
        //   $app->get('database')->table('users')   // default connection
        $this->app->singleton('database', fn () => new DatabaseManager());
        $this->app->alias('database', DatabaseManager::class);
        $this->app->alias('database', ConnectionManager::class);

        // Type-hinting Connection gets the current coroutine's default
        // connection, resolved per call (never shared between coroutines).
        $this->app->transient(Connection::class, fn () => DB::connection());
        $this->app->alias(Connection::class, ConnectionContract::class);
    }

    public function boot(): void
    {
        $this->configureFromConfig();

        if ($this->app->has('events')) {
            Model::setEventDispatcher($this->app->get('events'));
        }
    }

    /**
     * Configure the DB connection resolver from the "database" config file.
     */
    private function configureFromConfig(): void
    {
        if (!$this->app->has('config')) {
            return;
        }

        $config = $this->app->get('config')->get('database');

        if (
            !\is_array($config)
            || !isset($config['connections'])
            || !\is_array($config['connections'])
        ) {
            return;
        }

        DB::configure($config['connections'], $config['default'] ?? null);
    }
}

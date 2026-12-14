<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Ryra\Core\Container\ServiceProvider;

class DatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('db', function () {
            return DB::connection();
        });

        $this->app->alias('db', Connection::class);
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
        if ($this->app->has('config')) {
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

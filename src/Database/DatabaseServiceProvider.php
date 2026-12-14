<?php

declare(strict_types=1);

namespace Ryra\Core\Database;

use Ryra\Core\Container\ServiceProvider;

/**
 * Registers the database services and connects model events to the
 * application-level event dispatcher.
 *
 * Model events are dispatched as "eloquent.{event}: {ModelClass}":
 *
 *     $events->listen('eloquent.saved: App\Models\User', function (User $user) {
 *         // ...
 *     });
 */
class DatabaseServiceProvider extends ServiceProvider
{
    private bool $configured = false;

    public function register(): void
    {
        $this->app->singleton('db', function () {
            $this->configureFromConfig();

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
        if ($this->configured) {
            return;
        }

        if (!\function_exists('config') || !$this->app->has('config')) {
            return;
        }

        $config = \config('database');

        if (!\is_array($config) || !isset($config['connections']) || !\is_array($config['connections'])) {
            return;
        }

        DB::configure($config['connections'], $config['default'] ?? null);
        $this->configured = true;
    }
}

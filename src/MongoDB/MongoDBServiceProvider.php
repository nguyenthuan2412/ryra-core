<?php

declare(strict_types=1);

namespace Ryra\Core\MongoDB;

use Ryra\Core\Container\ServiceProvider;

class MongoDBServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // DB is a static manager like Ryra\Core\Database\DB; boot() configures
        // it from the framework configuration.
    }

    public function boot(): void
    {
        DB::configureFromConfig();
    }
}

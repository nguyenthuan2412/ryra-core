<?php

namespace Ryra\Core\RateLimit;

use Ryra\Core\Container\ServiceProvider;

class RateLimitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('rate_limit', fn ($app) => new RateLimitManager($app));
        $this->app->alias('rate_limit', RateLimitManager::class);
    }
}

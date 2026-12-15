<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc;

use Ryra\Core\Container\ServiceProvider;

class JsonRpcServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('jsonrpc.codec', fn () => new JsonRpcCodec());
        $this->app->alias('jsonrpc.codec', JsonRpcCodec::class);

        $this->app->singleton(MethodRegistry::class, fn () => new MethodRegistry());

        $this->app->singleton('jsonrpc.server', fn ($app) => new JsonRpcServer(
            $app->get('jsonrpc.codec'),
            $app->get(MethodRegistry::class),
        ));
        $this->app->alias('jsonrpc.server', JsonRpcServer::class);
    }

    public function boot(): void
    {
        $this->app->get('module.manager')->addExtend('jsonrpc', function (mixed $controllers) {
            foreach ((array) $controllers as $controller) {
                $this->app->get('jsonrpc.server')->controller($controller);
            }
        });
    }
}

<?php

namespace Ryra\Core\Container;

class ServiceProviderManager
{
    protected array $providers = [];

    public function __construct(protected \Ryra\Core\Contracts\Container\Container $container) {}

    public function register(string|array $serviceProvider): void
    {
        if (\is_array($serviceProvider)) {
            foreach ($serviceProvider as $provider) {
                $this->register($provider);
            }
            return;
        }

        if (
            \is_subclass_of($serviceProvider, ServiceProvider::class)
            && !\in_array($serviceProvider, $this->providers)
        ) {
            $provider = new $serviceProvider($this->container);
            $provider->register();
            $this->providers[$serviceProvider] = $provider;
        }
    }

    public function boot(?string $class = null): void
    {
        if (\is_null($class)) {
            foreach ($this->providers as $class => $provider) {
                $provider->boot();
                unset($this->providers[$class]);
            }
            return;
        }

        if (!empty($this->providers[$class])) {
            $provider = $this->providers[$class];
            $provider->boot();
            unset($this->providers[$class]);
        }
    }
}
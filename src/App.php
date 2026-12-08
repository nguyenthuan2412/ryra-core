<?php

namespace Ryra\Core;

use Ryra\Core\Container\AOP\AopProxyManager;
use Ryra\Core\Container\AOP\AspectCollector;
use Ryra\Core\Container\Proxy\ProxyManager;
use Ryra\Core\Container\Container;
use Closure;

class App extends Container
{
    const NAME = 'Ryra framework';

    const VERSION = '0.1';

    protected ?Closure $withMiddleware = null;

    protected ?Closure $withProviders = null;

    protected ?Closure $withAspects = null;

    protected ?Closure $terminateRequest = null;

    protected static ?App $instance = null;

    protected ?string $basePath;

    public static function getInstance(): static
    {
        if (\is_null(static::$instance)) {
            \Swoole\Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);

            static::$instance = new static;
            static::$instance->singleton('container', function () {
                return static::$instance;
            });
            static::$instance->alias('container', \Ryra\Core\Contracts\Container\Container::class);
            static::$instance->alias('container', static::class);
        }

        return static::$instance;
    }

    /**
     * @template T
     * @param class-string<T> $id
     * @return T
     */
    public static function service(string $id): mixed
    {
        return static::getInstance()->get($id);
    }

    public static function hasService(string $id): bool
    {
        return static::getInstance()->has($id);
    }

    public function getCoreVersion(): string
    {
        return static::VERSION;
    }

    public function getCoreName(): string
    {
        return static::NAME;
    }

    /**
     * Save the application run path.
     */
    public function setBasePath(string $path): static
    {
        if (\chdir($path)) {
            $this->basePath = $path;
            // Built-in proxy for Container::make()/injectProperties(), instead of Reflection on each call.
            $proxyFolder = \join_paths($path, 'storage', 'runtime', 'proxy');
            static::setProxyManager(ProxyManager::create($proxyFolder));
            // The AOP class writes to a file so that opcache/JIT can cache it; retain previously registered aspect (if any).
            static::setAopProxyManager(AopProxyManager::create(
                static::getAopProxyManager()?->getAspects() ?? new AspectCollector(),
                $proxyFolder,
            ));
        }
        return $this;
    }

    /**
     * Get the path to run application.
     */
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    /**
     * Get the current working directory path.
     */
    public static function root(): string
    {
        return static::getInstance()->getBasePath();
    }

    public static function baseUrl(): string
    {
        return \config('app.url');
    }

    /**
     * Set the current locale for this coroutine/request.
     *
     * @param string $locale
     * @return void
     */
    public static function setLocale(string $locale): void
    {
        App::service('translator')->setLocale($locale);
    }

    /**
     * Get the current locale.
     *
     * @return string
     */
    public static function getLocale(): string
    {
        return App::service('translator')->getLocale();
    }

    public static function environment(string|array|null $environment = null): bool|string
    {
        $appEnv = $_SERVER['APP_ENV'] ?? 'local';
        if (\is_array($environment)) {
            return \in_array($appEnv, $environment);
        }

        if (\is_string($environment)) {
            return $appEnv === $environment;
        }

        return $appEnv;
    }

    public static function environmentFile(): string
    {
        $environment = static::environment();
        return $environment == 'local' ? '.env' : ".env.$environment";
    }

    public static function isProduction(): bool
    {
        return static::environment('production');
    }

    public static function isLocal(): bool
    {
        return static::environment('local');
    }

    public static function isStaging(): bool
    {
        return static::environment('staging');
    }

    /**
     * Get the path of config.
     */
    public function getConfigPath(): string
    {
        return \join_paths($this->basePath, 'config');
    }

    /**
     * Get the path of the storage you are using.
     */
    public function storagePath(?string $path = null): string
    {
        if (\is_null($path)) {
            return \join_paths($this->basePath, 'storage');
        }

        return \join_paths($this->basePath, 'storage', ltrim($path, DS));
    }
    
    /**
     * Register global middleware
     */
    public function withMiddleware(Closure $callback): static
    {
        $this->withMiddleware = $callback;
        return $this;
    }

    /**
     * Register default providers
     */
    public function withProviders(Closure $callback): static
    {
        $this->withProviders = $callback;
        return $this;
    }

    /**
     * Register aspect (AOP). Run before booting the service provider so that the created service has a proxy.
     */
    public function withAspects(Closure $callback): static
    {
        $this->withAspects = $callback;
        return $this;
    }

    /**
     * Initialize console application.
     */
    public function start(): int
    {
        $this->bootServiceProviders();
        $this->applyIniSettings();
        $this->registerGlobalMiddlewares();
        return $this->get('console')->run();
    }

    public function terminateRequest(Closure $callback): static
    {
        $this->terminateRequest = $callback;
        return $this;
    }

    public function getTerminateRequest(): ?Closure
    {
        return $this->terminateRequest;
    }

    protected function registerGlobalMiddlewares(): void
    {
        if (!empty($callback = $this->withMiddleware)) {
            $callback($this->get('middleware.collection'));
        }
    }

    protected function applyIniSettings(): void
    {
        $iniSettings = \config('app.ini_settings', []);
        foreach ($iniSettings as $key => $value) {
            \ini_set($key, $value);
        }
    }

    /**
     * Register the service provider and start it up.
     */
    public function bootServiceProviders(): void
    {
        $providerManager = $this->get('service_provider_manager');

        if (!empty($callback = $this->withAspects)) {
            $callback(static::aspects());
        }

        if (!empty($callback = $this->withProviders)) {
            $callback($providerManager);
        }

        $providerManager->boot();
    }
}
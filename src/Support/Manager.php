<?php

namespace Ryra\Core\Support;

abstract class Manager
{
    protected array $drivers = [];

    abstract public function getDefaultDriver(): string;

    public function driver(?string $driver = null, array $params = []): mixed
    {
        if (is_null($driver)) {
            $driver = $this->getDefaultDriver();
        }

        if (is_null($method = $this->getMethodByDriver($driver))) {
            $driver = Str::studly($driver);
            $method = "create{$driver}Driver";
            $this->drivers[$driver] = $method;
        }

        return $this->$method(...$params);
    }

    protected function getMethodByDriver(string $driver): ?string
    {
        return $this->drivers[$driver] ?? null;
    }

    public function __call(string $method, array $arguments = [])
    {
        $this->ensureNotMissingDriver($method);

        return $this->driver()->$method(...$arguments);
    }

    /**
     * Must come first in every __call() that forwards to the default driver:
     * driver() ends up there when create{Name}Driver() does not exist, and
     * asking for the default driver again would never end.
     */
    protected function ensureNotMissingDriver(string $method): void
    {
        if (preg_match('/^create(.+)Driver$/', $method, $matches)) {
            throw new \Error(sprintf(
                'Driver [%s] is not supported by %s: there is no %s() method.',
                lcfirst($matches[1]),
                static::class,
                $method
            ));
        }
    }
}

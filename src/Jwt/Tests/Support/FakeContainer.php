<?php

namespace Ryra\Core\Jwt\Tests\Support;

use Ryra\Core\Contracts\Container\Container;

/**
 * Minimal container for unit tests that only need get()/has().
 */
class FakeContainer implements Container
{
    public function __construct(private array $bindings = []) {}

    public static function getInstance(): static
    {
        return new static();
    }

    public function get(string $id): mixed
    {
        if (!array_key_exists($id, $this->bindings)) {
            throw new \RuntimeException("No binding for [{$id}]");
        }

        $value = $this->bindings[$id];

        return $value instanceof \Closure ? $value($this) : $value;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->bindings);
    }

    public function singleton(string $id, callable $callback): void
    {
        $this->bindings[$id] = fn (self $container) => $callback($container);
    }

    public function singletonIf(string $id, callable $callback): void
    {
        if (!$this->has($id)) {
            $this->singleton($id, $callback);
        }
    }

    public function transient(string $id, callable $callback): void
    {
        $this->singleton($id, $callback);
    }

    public function transientIf(string $id, callable $callback): void
    {
        if (!$this->has($id)) {
            $this->transient($id, $callback);
        }
    }

    public function scoped(string $id, callable $callback): void
    {
        $this->singleton($id, $callback);
    }

    public function scopedIf(string $id, callable $callback): void
    {
        if (!$this->has($id)) {
            $this->scoped($id, $callback);
        }
    }

    public function alias(string $id, string $alias): self
    {
        return $this;
    }

    public function getAlias(string $id): array
    {
        return [];
    }

    public function forgetScopedInstances(): void
    {
    }

    public static function make(string $concrete, array $parameters = []): object
    {
        return new $concrete(...$parameters);
    }

    public static function call(\Closure|array $callback, array $parameters = []): mixed
    {
        return $callback(...$parameters);
    }

    public function __wakeup()
    {
    }
}

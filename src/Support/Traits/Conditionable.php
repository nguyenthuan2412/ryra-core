<?php

namespace Ryra\Core\Support\Traits;

use Closure;

trait Conditionable
{
    /**
     * Apply the callback if the given "value" is truthy. A closure is called to get the value.
     */
    public function when(mixed $value, callable $callback, ?callable $default = null): mixed
    {
        $value = $value instanceof Closure ? $value($this) : $value;

        if ($value) {
            return $callback($this, $value) ?? $this;
        } elseif ($default) {
            return $default($this, $value) ?? $this;
        }

        return $this;
    }

    /**
     * Apply the callback if the given "value" is falsy. A closure is called to get the value.
     */
    public function unless(mixed $value, callable $callback, ?callable $default = null): mixed
    {
        $value = $value instanceof Closure ? $value($this) : $value;

        if (!$value) {
            return $callback($this, $value) ?? $this;
        } elseif ($default) {
            return $default($this, $value) ?? $this;
        }

        return $this;
    }
}
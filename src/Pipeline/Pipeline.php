<?php

namespace Ryra\Core\Pipeline;

use Ryra\Core\App;

class Pipeline
{
    protected mixed $passable;

    protected array $pipes = [];

    protected mixed $destination;

    protected string $method = 'handle';

    /**
     * Set the object being sent through the pipeline.
     */
    public function send(mixed $passable): static
    {
        $this->passable = $passable;
        return $this;
    }

    /**
     * Set the array of pipes.
     */
    public function through(array $pipes): static
    {
        return $this->pipe($pipes);
    }

    /**
     * Push additional pipes onto the pipeline.
     */
    public function pipe(array $pipes): static
    {
        foreach ($pipes as $pipe) {
            $this->pipes[] = $pipe;
        }
        return $this;
    }

    /**
     * Set the method to call on the pipes.
     */
    public function via(string $method): static
    {
        $this->method = $method;
        return $this;
    }

    /**
     * Run the pipeline with a final destination callback.
     */
    public function then(callable $destination): mixed
    {
        $next = $destination;

        for ($i = count($this->pipes) - 1; $i >= 0; --$i) {
            $pipe = $this->pipes[$i];

            if (\is_string($pipe)) {
                $pipe = App::make($pipe);
            }

            $next = static fn($passable) => $pipe->{$this->method}(
                $passable,
                $next
            );
        }

        return $next($this->passable);
    }

    /**
     * Run the pipeline and return the result.
     */
    public function thenReturn(): mixed
    {
        return $this->then(static fn($passable) => $passable);
    }
}
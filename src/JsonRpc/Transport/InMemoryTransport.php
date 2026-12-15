<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Transport;

class InMemoryTransport implements TransportInterface
{
    /** @var string[] */
    public array $sent = [];

    /** @var string[] */
    private array $incoming = [];

    private bool $closed = false;

    public function push(string ...$payloads): static
    {
        foreach ($payloads as $payload) {
            $this->incoming[] = $payload;
        }

        return $this;
    }

    public function send(string $payload): void
    {
        $this->sent[] = $payload;
    }

    public function receive(?float $timeout = null): ?string
    {
        return \array_shift($this->incoming);
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @return string[]
     */
    public function pending(): array
    {
        return $this->incoming;
    }
}

<?php

namespace Ryra\Core\Messenger;

use Ryra\Core\Messenger\Stamp\StampInterface;
use Ryra\Core\Messenger\Stamp\DelayStamp;
use Ryra\Core\Pipeline\Pipeline;
use Ryra\Core\App;
use Ryra\Core\Messenger\Transport\ConsumableTransportInterface;
use DateInterval;

class Envelope
{
    private string $connection;

    private ?string $queue;

    private bool $queueChosen = false;

    public function __construct(
        private object $body,
        private array $stamps = [],
        private array $middlewares = [],
        private bool $sendable = true,
        ?string $connection = null,
    )
    {
        $this->connection = $connection ?? (string) config('messenger.default');
        $this->queue = config("messenger.connections.{$this->connection}.queue");
    }

    public function getConnection(): string
    {
        return $this->connection;
    }

    /** Destination Queue; null = default transport queue. */
    public function getQueue(): ?string
    {
        return $this->queue;
    }

    public function getBody(): object
    {
        return $this->body;
    }

    public function delay(int|DateInterval $interval): static
    {
        return $this->addStamp(new DelayStamp($interval));
    }

    public function onConnection(string $connection): static
    {
        $this->connection = $connection;
        // Change connection: default queue according to new connection, unless queue has been selected with onQueue().
        if (!$this->queueChosen) {
            $this->queue = config("messenger.connections.{$connection}.queue");
        }
        return $this;
    }

    public function onQueue(string $queue): static
    {
        $this->queue = $queue;
        $this->queueChosen = true;
        return $this;
    }

    public function hasStamp(string $stamp): bool
    {
        return isset($this->stamps[$stamp]);
    }

    public function getStamp(string $stamp): mixed
    {
        return $this->stamps[$stamp] ?? null;
    }

    public function getStamps(?string $type = null): array
    {
        if (is_null($type)) {
            return $this->stamps;
        }

        return array_filter($this->stamps, fn (StampInterface $stamp) => $stamp instanceof $type);
    }

    public function withoutStampsOfType(string $type): array
    {
        return array_filter($this->stamps, fn (StampInterface $stamp) => !($stamp instanceof $type));
    }

    public function addStamp(StampInterface $stamp): static
    {
        $this->stamps[get_class($stamp)] = $stamp;
        return $this;
    }

    public function __destruct()
    {
        if ($this->sendable) {
            (new Pipeline())
                ->send($this)
                ->through($this->middlewares)
                ->then(function (Envelope $envelope) {
                    $transport = App::service('messenger.transport')->createTransport($this->connection);
                    try {
                        $transport->send($envelope);
                    } finally {
                        // Each send opens a separate connection (AMQP: TCP + channel): close immediately. If not closed then connect
                        // persists (channel <-> connection circular reference, GC rarely cleans up) and leaks with each send
                        // in a long running process (Swoole web, worker reschedules for 5 seconds).
                        if ($transport instanceof ConsumableTransportInterface) {
                            $transport->close();
                        }
                    }
                });
        }
    }
}
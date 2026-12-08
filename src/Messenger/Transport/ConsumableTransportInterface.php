<?php

namespace Ryra\Core\Messenger\Transport;

use Ryra\Core\Messenger\Envelope;

/** Transport receives push messages (broker sends to worker, not asked periodically). */
interface ConsumableTransportInterface extends TransportInterface
{
    /**
     * @param string[] $queues
     * @param callable(Envelope): void $handle
     */
    public function consume(array $queues, callable $handle, ?callable $onTick = null, ?callable $shouldStop = null, ?int $prefetch = null): void;

    /** Returns the message to the queue for reprocessing. */
    public function requeue(Envelope $envelope): void;

    public function close(): void;
}

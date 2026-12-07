<?php

namespace Ryra\Core\Messenger\Transport;

use Ryra\Core\Messenger\Envelope;

/** Transport nhận message dạng đẩy (broker gửi tới worker, không phải hỏi định kỳ). */
interface ConsumableTransportInterface extends TransportInterface
{
    /**
     * @param string[] $queues
     * @param callable(Envelope): void $handle
     */
    public function consume(array $queues, callable $handle, ?callable $onTick = null, ?callable $shouldStop = null, ?int $prefetch = null): void;

    /** Trả message về queue để xử lý lại. */
    public function requeue(Envelope $envelope): void;

    public function close(): void;
}

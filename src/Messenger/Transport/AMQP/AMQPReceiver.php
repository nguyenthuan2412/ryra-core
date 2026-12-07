<?php

namespace Ryra\Core\Messenger\Transport\AMQP;

use PhpAmqpLib\Message\AMQPMessage;
use Ryra\Core\Log\Log;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\JsonSerializer;
use Ryra\Core\Messenger\Serialization\SerializerInterface;
use Ryra\Core\Messenger\Transport\ReceiverInterface;

class AMQPReceiver implements ReceiverInterface
{
    public function __construct(private Connection $connection, private SerializerInterface $serializer)
    {
    }

    /** Kéo một message từ các queue (thứ tự ưu tiên theo mảng), null nếu đều trống. */
    public function get(array $queues = []): ?Envelope
    {
        foreach ($queues ?: [$this->connection->config()->defaultQueue()] as $queue) {
            if (($message = $this->connection->get($queue)) !== null) {
                return $this->toEnvelope($message, $queue);
            }
        }

        return null;
    }

    /**
     * Nhận dạng đẩy: $handle(Envelope) cho từng message (worker tự ack / reject).
     *
     * @param string[] $queues
     */
    public function consume(array $queues, callable $handle, ?callable $onTick = null, ?callable $shouldStop = null, ?int $prefetch = null): void
    {
        $queues = $queues ?: [$this->connection->config()->defaultQueue()];
        $this->connection->consume(
            $queues,
            $prefetch ?? $this->connection->config()->prefetch(),
            function (AMQPMessage $m) use ($handle) {
                // Message hỏng (không giải mã được) bị loại ngay: ném lỗi ra ngoài sẽ làm worker kết nối lại và nhận lại
                // đúng message đó mãi mãi.
                try {
                    $envelope = $this->toEnvelope($m, (string) $m->getRoutingKey());
                } catch (\Throwable $e) {
                    Log::error('[messenger] Bỏ message không giải mã được', ['queue' => $m->getRoutingKey(), 'error' => $e->getMessage()]);
                    $m->nack(false);

                    return;
                }
                $handle($envelope);
            },
            $onTick,
            $shouldStop,
        );
    }

    public function ack(Envelope $envelope): void
    {
        $envelope->getStamp(AMQPReceivedStamp::class)?->getMessage()->ack();
    }

    /** Từ chối, không đưa lại queue (queue có dead-letter thì message sang đó). */
    public function reject(Envelope $envelope): void
    {
        $envelope->getStamp(AMQPReceivedStamp::class)?->getMessage()->nack(false);
    }

    /** Trả message về queue để xử lý lại. */
    public function requeue(Envelope $envelope): void
    {
        $envelope->getStamp(AMQPReceivedStamp::class)?->getMessage()->nack(true);
    }

    private function toEnvelope(AMQPMessage $message, string $queue): Envelope
    {
        // Chọn cách giải mã theo content_type của từng message: JSON (từ service ngoài PHP) hoặc serializer mặc định.
        $contentType = $message->has('content_type') ? (string) $message->get('content_type') : '';
        $body = $contentType === JsonSerializer::CONTENT_TYPE
            ? (new JsonSerializer())->decode($message->getBody())
            : $this->serializer->decode($message->getBody());
        if (!is_object($body)) {
            throw new \UnexpectedValueException("Message trong queue {$queue} không giải mã được thành object.");
        }

        return (new Envelope($body, sendable: false))
            ->onQueue($queue)
            ->addStamp(new AMQPReceivedStamp($message, $queue));
    }
}

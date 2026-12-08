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

    /** Pull a message from the queues (array priority order), null if all are empty. */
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
     * Push identifier: $handle(Envelope) for each message (worker self-ack / reject).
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
                // Corrupt messages (cannot be decoded) are immediately discarded: throwing an error will cause the worker to reconnect and receive it again
                // That message stays true forever.
                try {
                    $envelope = $this->toEnvelope($m, (string) $m->getRoutingKey());
                } catch (\Throwable $e) {
                    Log::error('[messenger] Discard messages that cannot be decoded', ['queue' => $m->getRoutingKey(), 'error' => $e->getMessage()]);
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

    /** Refuse, do not return to the queue (if the queue has a dead letter, the message will go there). */
    public function reject(Envelope $envelope): void
    {
        $envelope->getStamp(AMQPReceivedStamp::class)?->getMessage()->nack(false);
    }

    /** Returns the message to the queue for reprocessing. */
    public function requeue(Envelope $envelope): void
    {
        $envelope->getStamp(AMQPReceivedStamp::class)?->getMessage()->nack(true);
    }

    private function toEnvelope(AMQPMessage $message, string $queue): Envelope
    {
        // Choose the decoding method according to the content_type of each message: JSON (from a service outside of PHP) or default serializer.
        $contentType = $message->has('content_type') ? (string) $message->get('content_type') : '';
        $body = $contentType === JsonSerializer::CONTENT_TYPE
            ? (new JsonSerializer())->decode($message->getBody())
            : $this->serializer->decode($message->getBody());
        if (!is_object($body)) {
            throw new \UnexpectedValueException("Message trong queue {$queue} cannot be decoded into object.");
        }

        return (new Envelope($body, sendable: false))
            ->onQueue($queue)
            ->addStamp(new AMQPReceivedStamp($message, $queue));
    }
}

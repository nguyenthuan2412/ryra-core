<?php

namespace Ryra\Core\Messenger\Transport\AMQP;

use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\SerializerInterface;
use Ryra\Core\Messenger\Transport\ConsumableTransportInterface;

class AMQPTransport implements ConsumableTransportInterface
{
    protected Connection $connection;

    protected ?AMQPReceiver $receiver = null;

    protected ?AMQPSender $sender = null;

    public function __construct(array $config, protected SerializerInterface $serializer)
    {
        $this->connection = new Connection(new AMQPConfig($config));
    }

    public function get(array $queues = []): ?Envelope
    {
        return $this->getReceiver()->get($queues);
    }

    public function consume(array $queues, callable $handle, ?callable $onTick = null, ?callable $shouldStop = null, ?int $prefetch = null): void
    {
        $this->getReceiver()->consume($queues, $handle, $onTick, $shouldStop, $prefetch);
    }

    public function ack(Envelope $envelope): void
    {
        $this->getReceiver()->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->getReceiver()->reject($envelope);
    }

    public function requeue(Envelope $envelope): void
    {
        $this->getReceiver()->requeue($envelope);
    }

    public function send(Envelope $envelope): Envelope
    {
        return $this->getSender()->send($envelope);
    }

    public function close(): void
    {
        $this->connection->close();
    }

    private function getReceiver(): AMQPReceiver
    {
        return $this->receiver ??= new AMQPReceiver($this->connection, $this->serializer);
    }

    private function getSender(): AMQPSender
    {
        return $this->sender ??= new AMQPSender($this->connection, $this->serializer);
    }
}

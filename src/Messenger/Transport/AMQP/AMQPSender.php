<?php

namespace Ryra\Core\Messenger\Transport\AMQP;

use PhpAmqpLib\Message\AMQPMessage;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\JsonMessage;
use Ryra\Core\Messenger\Serialization\JsonSerializer;
use Ryra\Core\Messenger\Serialization\SerializerInterface;
use Ryra\Core\Messenger\Stamp\DelayStamp;
use Ryra\Core\Messenger\Transport\SenderInterface;

class AMQPSender implements SenderInterface
{
    public function __construct(private Connection $connection, private SerializerInterface $serializer)
    {
    }

    public function send(Envelope $envelope): Envelope
    {
        // Message đánh dấu JsonMessage đi dạng JSON (service ngoài PHP đọc được); còn lại dùng serializer mặc định.
        $body = $envelope->getBody();
        $json = $body instanceof JsonMessage;
        $message = new AMQPMessage($json ? (new JsonSerializer())->encode($body) : $this->serializer->encode($body), [
            'content_type' => $json ? JsonSerializer::CONTENT_TYPE : 'application/x-php-serialized',
            'timestamp' => time(),
        ]);
        $delay = $envelope->getStamp(DelayStamp::class);

        $this->connection->publishMessage($message, (string) $envelope->getQueue(), $delay ? $delay->getDelay() * 1000 : 0);

        return $envelope;
    }
}

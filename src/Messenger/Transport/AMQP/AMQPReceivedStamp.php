<?php

namespace Ryra\Core\Messenger\Transport\AMQP;

use PhpAmqpLib\Message\AMQPMessage;
use Ryra\Core\Messenger\Stamp\NonSendableStampInterface;

/** Original message received from RabbitMQ: need to properly ack / nack that message. */
class AMQPReceivedStamp implements NonSendableStampInterface
{
    public function __construct(private AMQPMessage $message, private string $queue)
    {
    }

    public function getMessage(): AMQPMessage
    {
        return $this->message;
    }

    public function getQueue(): string
    {
        return $this->queue;
    }
}

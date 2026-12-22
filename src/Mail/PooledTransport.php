<?php

namespace Ryra\Core\Mail;

use Ryra\Core\Contracts\Pool\Pool;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends each message through a transport borrowed from the pool, so concurrent coroutines
 * never share one SMTP session.
 */
class PooledTransport implements TransportInterface
{
    public function __construct(private Pool $pool, private string $name) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $transport = $this->pool->get();

        try {
            return $transport->send($message, $envelope);
        } finally {
            $this->pool->release($transport);
        }
    }

    public function getPool(): Pool
    {
        return $this->pool;
    }

    public function __toString(): string
    {
        return "pool({$this->name})";
    }
}

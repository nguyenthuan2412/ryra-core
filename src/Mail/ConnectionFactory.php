<?php

namespace Ryra\Core\Mail;

use Closure;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use WeakMap;

/**
 * Logged-in SMTP transports kept open between messages, for a pooled mailer.
 *
 * Symfony reconnects a transport by itself after a failed send, resets the session after a
 * refused one, and checks an idle connection with NOOP before using it (its ping threshold),
 * so a transport can always go back to the pool.
 */
class ConnectionFactory implements \Ryra\Core\Contracts\Pool\ConnectionFactory
{
    /** @var WeakMap<SmtpTransport, int> */
    private WeakMap $lastUsed;

    /**
     * @param Closure(): SmtpTransport $transport
     */
    public function __construct(private Closure $transport)
    {
        $this->lastUsed = new WeakMap();
    }

    public function create(): object
    {
        $transport                  = ($this->transport)();
        $this->lastUsed[$transport] = time();

        return $transport;
    }

    public function destroy(object $client): void
    {
        $client->stop();
    }

    /**
     * The transport pings the server itself before its next message, and connects again if the
     * server has closed the connection.
     */
    public function ping(object $client): bool
    {
        return true;
    }

    public function reset(object $client): void
    {
        $this->lastUsed[$client] = time();
    }

    public function getLastQueryTime(object $client): int
    {
        return $this->lastUsed[$client] ?? 0;
    }
}

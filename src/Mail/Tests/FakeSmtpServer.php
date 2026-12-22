<?php

namespace Ryra\Core\Mail\Tests;

use Swoole\Coroutine\Server;
use Swoole\Coroutine\Server\Connection;

/**
 * A minimal SMTP server on 127.0.0.1, run in a coroutine: it counts connections and keeps what
 * it receives.
 */
final class FakeSmtpServer
{
    public readonly int $port;

    public int $connections = 0;

    /** @var list<string> */
    public array $messages = [];

    /** @var list<string> */
    public array $commands = [];

    /** Close the connection after each message, as a server does after its idle timeout. */
    public bool $closeAfterMessage = false;

    /** @var list<string> Recipients refused with 550 */
    public array $refuse = [];

    private Server $server;

    public function __construct()
    {
        $this->server = new Server('127.0.0.1', 0);
        $this->port   = $this->server->port;
        $this->server->handle(fn (Connection $connection) => $this->session($connection));
        \Swoole\Coroutine::create(fn () => $this->server->start());
    }

    public function stop(): void
    {
        $this->server->shutdown();
    }

    private function session(Connection $connection): void
    {
        $this->connections++;
        $socket = $connection->exportSocket();
        $socket->send("220 fake ESMTP\r\n");
        $buffer = '';
        $data   = false;

        while (true) {
            $chunk = $socket->recv();
            if ($chunk === '' || $chunk === false) {
                return;
            }
            $buffer .= $chunk;

            while (true) {
                if ($data) {
                    $end = strpos($buffer, "\r\n.\r\n");
                    if ($end === false) {
                        break;
                    }
                    $this->messages[] = substr($buffer, 0, $end);
                    $buffer           = substr($buffer, $end + 5);
                    $data             = false;
                    $socket->send("250 queued\r\n");
                    if ($this->closeAfterMessage) {
                        $socket->close();

                        return;
                    }
                    continue;
                }

                $eol = strpos($buffer, "\r\n");
                if ($eol === false) {
                    break;
                }
                $line   = substr($buffer, 0, $eol);
                $buffer = substr($buffer, $eol + 2);
                $this->commands[] = $line;

                $verb = strtoupper(substr($line, 0, 4));
                $socket->send(match (true) {
                    $verb === 'EHLO' => "250-fake\r\n250 8BITMIME\r\n",
                    $verb === 'DATA' => "354 go on\r\n",
                    $verb === 'QUIT' => "221 bye\r\n",
                    $verb === 'RCPT' && $this->refused($line) => "550 no such user\r\n",
                    default => "250 ok\r\n",
                });
                if ($verb === 'DATA') {
                    $data = true;
                }
                if ($verb === 'QUIT') {
                    $socket->close();

                    return;
                }
            }
        }
    }

    private function refused(string $line): bool
    {
        foreach ($this->refuse as $address) {
            if (str_contains($line, "<$address>")) {
                return true;
            }
        }

        return false;
    }
}

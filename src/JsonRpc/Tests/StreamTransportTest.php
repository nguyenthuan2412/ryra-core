<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ryra\Core\JsonRpc\Transport\Framing\ContentLengthFraming;
use Ryra\Core\JsonRpc\Transport\Framing\LineFraming;
use Ryra\Core\JsonRpc\Transport\InMemoryTransport;
use Ryra\Core\JsonRpc\Transport\StreamTransport;

class StreamTransportTest extends TestCase
{
    /**
     * @return array{0: resource, 1: resource}
     */
    private function pair(): array
    {
        $pair = \stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);

        return $pair;
    }

    public function test_line_framing_round_trip(): void
    {
        [$a, $b] = $this->pair();

        $client = new StreamTransport($a, $a, new LineFraming());
        $server = new StreamTransport($b, $b, new LineFraming());

        $client->send('{"jsonrpc":"2.0","method":"ping"}');
        $this->assertSame('{"jsonrpc":"2.0","method":"ping"}', $server->receive(1.0));

        $server->send('{"jsonrpc":"2.0","id":1,"result":"pong"}');
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":"pong"}', $client->receive(1.0));

        $client->close();
        $server->close();
    }

    public function test_line_framing_writes_newline_and_reads(): void
    {
        $stream = \fopen('php://memory', 'r+');
        $framing = new LineFraming();

        $framing->write($stream, '{"a":1}');
        \rewind($stream);

        $this->assertSame("{\"a\":1}\n", \stream_get_contents($stream));

        \rewind($stream);
        $this->assertSame('{"a":1}', $framing->read($stream));
        $this->assertNull($framing->read($stream));

        \fclose($stream);
    }

    public function test_line_framing_rejects_multiline_payload(): void
    {
        $stream = \fopen('php://memory', 'r+');
        $this->expectException(\RuntimeException::class);

        try {
            (new LineFraming())->write($stream, "{\n}");
        } finally {
            \fclose($stream);
        }
    }

    public function test_content_length_framing_round_trip(): void
    {
        [$a, $b] = $this->pair();

        $client = new StreamTransport($a, $a, new ContentLengthFraming());
        $server = new StreamTransport($b, $b, new ContentLengthFraming());

        $payload = '{"jsonrpc":"2.0","method":"ping"}';
        $client->send($payload);

        $this->assertSame($payload, $server->receive(1.0));

        $client->close();
        $server->close();
    }

    public function test_content_length_framing_header_format(): void
    {
        $stream = \fopen('php://memory', 'r+');
        $framing = new ContentLengthFraming();

        $framing->write($stream, '{"a":1}');
        \rewind($stream);

        $this->assertSame("Content-Length: 7\r\n\r\n{\"a\":1}", \stream_get_contents($stream));

        \rewind($stream);
        $this->assertSame('{"a":1}', $framing->read($stream));
        $this->assertNull($framing->read($stream));

        \fclose($stream);
    }

    public function test_receive_returns_null_on_timeout(): void
    {
        [$a, $b] = $this->pair();
        $transport = new StreamTransport($a, $a);

        $this->assertNull($transport->receive(0.05));

        $transport->close();
        if (\is_resource($b)) {
            \fclose($b);
        }
    }

    public function test_in_memory_transport(): void
    {
        $transport = new InMemoryTransport();
        $transport->push('one', 'two');
        $transport->send('three');

        $this->assertSame('one', $transport->receive());
        $this->assertSame('two', $transport->receive());
        $this->assertNull($transport->receive());
        $this->assertSame(['three'], $transport->sent);
        $this->assertSame([], $transport->pending());

        $transport->close();
        $this->assertTrue($transport->isClosed());
    }

    public function test_stream_transport_rejects_invalid_resources(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StreamTransport('not-a-resource', 'not-a-resource');
    }
}

<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\JsonRpc\ErrorCode;
use Ryra\Core\JsonRpc\Exception\JsonRpcException;
use Ryra\Core\JsonRpc\JsonRpcClient;
use Ryra\Core\JsonRpc\Transport\TransportInterface;

class FakeJsonRpcClientTransport implements TransportInterface
{
    /** @var string[] */
    public array $sent = [];

    /** @var string[] */
    private array $incoming = [];

    public function push(string ...$payloads): void
    {
        foreach ($payloads as $payload) {
            $this->incoming[] = $payload;
        }
    }

    public function send(string $payload): void
    {
        $this->sent[] = $payload;
    }

    public function receive(?float $timeout = null): ?string
    {
        return \array_shift($this->incoming);
    }

    public function close(): void {}
}

class JsonRpcClientTest extends TestCase
{
    public function test_request_returns_result(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push('{"jsonrpc":"2.0","id":1,"result":3}');

        $client = new JsonRpcClient($transport);

        $this->assertSame(3, $client->request('sum', ['a' => 1, 'b' => 2]));

        $sent = \json_decode($transport->sent[0], true);
        $this->assertSame('2.0', $sent['jsonrpc']);
        $this->assertSame('sum', $sent['method']);
        $this->assertSame(['a' => 1, 'b' => 2], $sent['params']);
        $this->assertSame(1, $sent['id']);
    }

    public function test_request_uses_incrementing_ids(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(
            '{"jsonrpc":"2.0","id":1,"result":"one"}',
            '{"jsonrpc":"2.0","id":2,"result":"two"}',
        );

        $client = new JsonRpcClient($transport);

        $this->assertSame('one', $client->request('first'));
        $this->assertSame('two', $client->request('second'));

        $this->assertSame(1, \json_decode($transport->sent[0], true)['id']);
        $this->assertSame(2, \json_decode($transport->sent[1], true)['id']);
    }

    public function test_request_throws_remote_error(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found: x","data":{"method":"x"}}}'
        );

        $client = new JsonRpcClient($transport);

        try {
            $client->request('x');
            $this->fail('Expected JsonRpcException');
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $e->getRpcCode());
            $this->assertSame('Method not found: x', $e->getMessage());
            $this->assertSame(['method' => 'x'], $e->getRpcData());
        }
    }

    public function test_notify_sends_notification_without_id(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $client = new JsonRpcClient($transport);

        $client->notify('ping', ['x' => 1]);

        $this->assertCount(1, $transport->sent);
        $sent = \json_decode($transport->sent[0], true);
        $this->assertSame('ping', $sent['method']);
        $this->assertSame(['x' => 1], $sent['params']);
        $this->assertArrayNotHasKey('id', $sent);
    }

    public function test_client_handles_server_request_while_waiting_for_response(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(
            '{"jsonrpc":"2.0","id":99,"method":"ask","params":{"q":"hi"}}',
            '{"jsonrpc":"2.0","id":1,"result":"pong"}',
        );

        $client = new JsonRpcClient($transport);
        $client->on('ask', fn (array $params): string => 'answer:' . $params['q']);

        $this->assertSame('pong', $client->request('ping'));
        $this->assertCount(2, $transport->sent);

        $response = \json_decode($transport->sent[1], true);
        $this->assertSame(99, $response['id']);
        $this->assertSame('answer:hi', $response['result']);
    }

    public function test_client_returns_method_not_found_for_unknown_server_request(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(
            '{"jsonrpc":"2.0","id":5,"method":"unknown"}',
            '{"jsonrpc":"2.0","id":1,"result":"ok"}',
        );

        $client = new JsonRpcClient($transport);

        $this->assertSame('ok', $client->request('ping'));

        $response = \json_decode($transport->sent[1], true);
        $this->assertSame(5, $response['id']);
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $response['error']['code']);
    }

    public function test_client_handles_server_notification_without_reply(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(
            '{"jsonrpc":"2.0","method":"note","params":{"x":1}}',
            '{"jsonrpc":"2.0","id":1,"result":"ok"}',
        );

        $received = null;
        $client = new JsonRpcClient($transport);
        $client->on('note', function (array $params) use (&$received): void {
            $received = $params;
        });

        $this->assertSame('ok', $client->request('ping'));
        $this->assertSame(['x' => 1], $received);
        $this->assertCount(1, $transport->sent);
    }

    public function test_client_handles_batch_with_server_request_and_matching_response(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(\json_encode([
            ['jsonrpc' => '2.0', 'id' => 99, 'method' => 'ask', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 1, 'result' => 'pong'],
        ]));

        $client = new JsonRpcClient($transport);
        $client->on('ask', fn (): string => 'answer');

        $this->assertSame('pong', $client->request('ping'));
        $this->assertCount(2, $transport->sent);

        $response = \json_decode($transport->sent[1], true);
        $this->assertSame(99, $response['id']);
        $this->assertSame('answer', $response['result']);
    }

    public function test_client_ignores_unmatched_response_id(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $transport->push(
            '{"jsonrpc":"2.0","id":42,"result":"wrong"}',
            '{"jsonrpc":"2.0","id":1,"result":"right"}',
        );

        $client = new JsonRpcClient($transport);

        $this->assertSame('right', $client->request('ping'));
    }

    public function test_request_throws_when_connection_closed(): void
    {
        $transport = new FakeJsonRpcClientTransport();
        $client = new JsonRpcClient($transport);

        try {
            $client->request('ping');
            $this->fail('Expected JsonRpcException');
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::INTERNAL_ERROR, $e->getRpcCode());
        }
    }
}

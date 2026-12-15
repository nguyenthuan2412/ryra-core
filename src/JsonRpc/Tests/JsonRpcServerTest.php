<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\JsonRpc\ErrorCode;
use Ryra\Core\JsonRpc\Exception\InvalidParamsException;
use Ryra\Core\JsonRpc\JsonRpcServer;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;
use Ryra\Core\JsonRpc\Transport\InMemoryTransport;

class JsonRpcServerTest extends TestCase
{
    private function server(): JsonRpcServer
    {
        $server = new JsonRpcServer();

        $server->on('sum', fn (array $params): int => (int) $params['a'] + (int) $params['b']);
        $server->on('ping', fn (): string => 'pong');
        $server->on('inspect', fn (array $params, Request|Notification $message): array => [
            'message' => 'hello ' . ($params['name'] ?? 'world'),
            'method' => $message->method,
            'notification' => $message->isNotification(),
        ]);
        $server->on('failInvalidParams', fn (): never => throw new InvalidParamsException('bad params', ['field' => 'a']));
        $server->on('boom', fn (): never => throw new \RuntimeException('kaput'));

        return $server;
    }

    private function decode(?string $payload): array
    {
        $this->assertNotNull($payload);

        return \json_decode($payload, true);
    }

    public function test_handles_successful_request(): void
    {
        $data = $this->decode($this->server()->handle(
            '{"jsonrpc":"2.0","id":1,"method":"sum","params":{"a":2,"b":3}}'
        ));

        $this->assertSame('2.0', $data['jsonrpc']);
        $this->assertSame(1, $data['id']);
        $this->assertSame(5, $data['result']);
        $this->assertArrayNotHasKey('error', $data);
    }

    public function test_handler_receives_params_and_message(): void
    {
        $data = $this->decode($this->server()->handle(
            '{"jsonrpc":"2.0","id":"abc","method":"inspect","params":{"name":"An"}}'
        ));

        $this->assertSame('abc', $data['id']);
        $this->assertSame([
            'message' => 'hello An',
            'method' => 'inspect',
            'notification' => false,
        ], $data['result']);
    }

    public function test_preserves_id_types(): void
    {
        $server = $this->server();

        $zero = $this->decode($server->handle('{"jsonrpc":"2.0","id":0,"method":"ping"}'));
        $this->assertSame(0, $zero['id']);
        $this->assertSame('pong', $zero['result']);

        $stringId = $this->decode($server->handle('{"jsonrpc":"2.0","id":"req-1","method":"ping"}'));
        $this->assertSame('req-1', $stringId['id']);

        $nullId = $this->decode($server->handle('{"jsonrpc":"2.0","id":null,"method":"ping"}'));
        $this->assertNull($nullId['id']);
        $this->assertSame('pong', $nullId['result']);
    }

    public function test_notification_produces_no_response(): void
    {
        $called = false;
        $server = new JsonRpcServer();
        $server->on('ping', function (array $params, Notification $message) use (&$called): void {
            $called = true;
        });

        $response = $server->handle('{"jsonrpc":"2.0","method":"ping","params":{"x":1}}');

        $this->assertNull($response);
        $this->assertTrue($called);
    }

    public function test_notification_error_is_swallowed_but_reported_to_callback(): void
    {
        $server = new JsonRpcServer();
        $captured = null;
        $server->on('boom', fn (): never => throw new \RuntimeException('nope'));
        $server->onNotificationError(function (Notification $notification, \Throwable $e) use (&$captured): void {
            $captured = [$notification->method, $e];
        });

        $response = $server->handle('{"jsonrpc":"2.0","method":"boom"}');

        $this->assertNull($response);
        $this->assertNotNull($captured);
        $this->assertSame('boom', $captured[0]);
        $this->assertSame('nope', $captured[1]->getMessage());
    }

    public function test_method_not_found_error(): void
    {
        $data = $this->decode($this->server()->handle(
            '{"jsonrpc":"2.0","id":9,"method":"missing"}'
        ));

        $this->assertSame(9, $data['id']);
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $data['error']['code']);
        $this->assertSame('Method not found: missing', $data['error']['message']);
    }

    public function test_invalid_params_exception_is_mapped(): void
    {
        $data = $this->decode($this->server()->handle(
            '{"jsonrpc":"2.0","id":1,"method":"failInvalidParams"}'
        ));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $data['error']['code']);
        $this->assertSame('bad params', $data['error']['message']);
        $this->assertSame(['field' => 'a'], $data['error']['data']);
    }

    public function test_unexpected_exception_is_internal_error(): void
    {
        $data = $this->decode($this->server()->handle(
            '{"jsonrpc":"2.0","id":1,"method":"boom"}'
        ));

        $this->assertSame(ErrorCode::INTERNAL_ERROR, $data['error']['code']);
        $this->assertSame('kaput', $data['error']['message']);
    }

    public function test_parse_error_generates_error_response_with_null_id(): void
    {
        $data = $this->decode($this->server()->handle('{bad json'));

        $this->assertNull($data['id']);
        $this->assertSame(ErrorCode::PARSE_ERROR, $data['error']['code']);
    }

    public function test_invalid_request_generates_error_response(): void
    {
        $server = $this->server();

        $withId = $this->decode($server->handle('{"id":5,"method":"sum","params":{}}'));
        $this->assertSame(5, $withId['id']);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $withId['error']['code']);

        $scalar = $this->decode($server->handle('"hello"'));
        $this->assertNull($scalar['id']);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $scalar['error']['code']);
    }

    public function test_handles_batch_with_requests_notifications_and_invalid_items(): void
    {
        $batch = \json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'sum', 'params' => ['a' => 1, 'b' => 2]],
            ['jsonrpc' => '2.0', 'method' => 'ping'],
            'oops',
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'failInvalidParams'],
        ]);

        $data = $this->decode($this->server()->handle($batch));

        $this->assertCount(3, $data);

        $this->assertSame(1, $data[0]['id']);
        $this->assertSame(3, $data[0]['result']);

        $this->assertNull($data[1]['id']);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $data[1]['error']['code']);

        $this->assertSame(2, $data[2]['id']);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $data[2]['error']['code']);
    }

    public function test_batch_with_only_notifications_returns_null(): void
    {
        $response = $this->server()->handle(
            '[{"jsonrpc":"2.0","method":"ping"},{"jsonrpc":"2.0","method":"ping"}]'
        );

        $this->assertNull($response);
    }

    public function test_empty_batch_returns_single_invalid_request_error(): void
    {
        $data = $this->decode($this->server()->handle('[]'));

        $this->assertArrayHasKey('error', $data);
        $this->assertNull($data['id']);
        $this->assertSame(ErrorCode::INVALID_REQUEST, $data['error']['code']);
    }

    public function test_serve_loops_over_transport_and_closes_it(): void
    {
        $transport = new InMemoryTransport();
        $transport->push(
            '{"jsonrpc":"2.0","id":1,"method":"sum","params":{"a":4,"b":5}}',
            '{"jsonrpc":"2.0","method":"ping"}',
        );

        $this->server()->serve($transport);

        $this->assertTrue($transport->isClosed());
        $this->assertCount(1, $transport->sent);

        $data = \json_decode($transport->sent[0], true);
        $this->assertSame(9, $data['result']);
    }
}

<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\JsonRpc\ErrorCode;
use Ryra\Core\JsonRpc\Exception\InvalidRequestException;
use Ryra\Core\JsonRpc\Exception\JsonRpcException;
use Ryra\Core\JsonRpc\Exception\ParseErrorException;
use Ryra\Core\JsonRpc\JsonRpcCodec;
use Ryra\Core\JsonRpc\Message\ErrorObject;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;
use Ryra\Core\JsonRpc\Message\Response;

class JsonRpcCodecTest extends TestCase
{
    private JsonRpcCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new JsonRpcCodec();
    }

    public function test_encodes_request(): void
    {
        $json = $this->codec->encode(new Request('sum', ['a' => 1, 'b' => 2], 7));
        $data = \json_decode($json, true);

        $this->assertSame('2.0', $data['jsonrpc']);
        $this->assertSame('sum', $data['method']);
        $this->assertSame(['a' => 1, 'b' => 2], $data['params']);
        $this->assertSame(7, $data['id']);
    }

    public function test_encodes_notification_without_id_or_empty_params(): void
    {
        $json = $this->codec->encode(new Notification('ping'));
        $data = \json_decode($json, true);

        $this->assertSame('2.0', $data['jsonrpc']);
        $this->assertSame('ping', $data['method']);
        $this->assertArrayNotHasKey('id', $data);
        $this->assertArrayNotHasKey('params', $data);
    }

    public function test_request_with_null_id_keeps_id_member(): void
    {
        $json = $this->codec->encode(new Request('ping', [], null));
        $data = \json_decode($json, true);

        $this->assertArrayHasKey('id', $data);
        $this->assertNull($data['id']);
    }

    public function test_response_with_null_result_keeps_result_member(): void
    {
        $json = $this->codec->encode(Response::success(1));
        $data = \json_decode($json, true);

        $this->assertArrayHasKey('result', $data);
        $this->assertNull($data['result']);
        $this->assertArrayNotHasKey('error', $data);
    }

    public function test_encodes_error_response_with_optional_data(): void
    {
        $withoutData = \json_decode(
            $this->codec->encode(Response::error(1, new ErrorObject(ErrorCode::METHOD_NOT_FOUND, 'Method not found'))),
            true,
        );
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $withoutData['error']['code']);
        $this->assertSame('Method not found', $withoutData['error']['message']);
        $this->assertArrayNotHasKey('data', $withoutData['error']);

        $withData = \json_decode(
            $this->codec->encode(Response::error(2, new ErrorObject(ErrorCode::INVALID_PARAMS, 'Invalid params', ['field' => 'a']))),
            true,
        );
        $this->assertSame(['field' => 'a'], $withData['error']['data']);
    }

    public function test_encodes_batch(): void
    {
        $json = $this->codec->encodeBatch([
            Response::success(1, 'one'),
            Response::error(2, new ErrorObject(ErrorCode::INTERNAL_ERROR, 'oops')),
        ]);
        $data = \json_decode($json, true);

        $this->assertCount(2, $data);
        $this->assertSame('one', $data[0]['result']);
        $this->assertSame(ErrorCode::INTERNAL_ERROR, $data[1]['error']['code']);
    }

    public function test_decodes_request_with_object_params(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","id":"abc","method":"sum","params":{"a":1,"b":2}}');
        $message = $this->codec->decodeMessage($decoded);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertSame('sum', $message->method);
        $this->assertSame(['a' => 1, 'b' => 2], $message->params);
        $this->assertSame('abc', $message->id);
        $this->assertFalse($message->isNotification());
    }

    public function test_decodes_notification_with_positional_params(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","method":"notify","params":[1,2,3]}');
        $message = $this->codec->decodeMessage($decoded);

        $this->assertInstanceOf(Notification::class, $message);
        $this->assertSame('notify', $message->method);
        $this->assertSame([1, 2, 3], $message->params);
        $this->assertTrue($message->isNotification());
    }

    public function test_request_with_null_id_is_not_a_notification(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","id":null,"method":"ping"}');
        $message = $this->codec->decodeMessage($decoded);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertNull($message->id);
    }

    public function test_request_with_zero_id_is_not_a_notification(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","id":0,"method":"ping"}');
        $message = $this->codec->decodeMessage($decoded);

        $this->assertInstanceOf(Request::class, $message);
        $this->assertSame(0, $message->id);
    }

    public function test_decodes_success_response_and_normalizes_nested_objects(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","id":1,"result":{"user":{"name":"An"},"list":[1,2]}}');
        $response = $this->codec->decodeResponse($decoded);

        $this->assertFalse($response->isError());
        $this->assertSame(1, $response->id);
        $this->assertSame(['user' => ['name' => 'An'], 'list' => [1, 2]], $response->result);
        $this->assertNull($response->error);
    }

    public function test_decodes_null_result_response(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","id":1,"result":null}');
        $response = $this->codec->decodeResponse($decoded);

        $this->assertFalse($response->isError());
        $this->assertNull($response->result);
        $this->assertNull($response->error);
    }

    public function test_decodes_error_response_with_explicit_null_data(): void
    {
        $decoded = $this->codec->parse('{"jsonrpc":"2.0","id":1,"error":{"code":-32603,"message":"x","data":null}}');
        $response = $this->codec->decodeResponse($decoded);

        $this->assertTrue($response->isError());
        $this->assertSame(-32603, $response->error->code);
        $this->assertSame('x', $response->error->message);
        $this->assertTrue($response->error->hasData);
        $this->assertNull($response->error->data);

        $reEncoded = \json_decode($this->codec->encode($response), true);
        $this->assertArrayHasKey('data', $reEncoded['error']);
        $this->assertNull($reEncoded['error']['data']);
    }

    public function test_decode_any_detects_request_by_method_member(): void
    {
        $request = $this->codec->decodeAny($this->codec->parse('{"jsonrpc":"2.0","id":1,"method":"m"}'));
        $response = $this->codec->decodeAny($this->codec->parse('{"jsonrpc":"2.0","id":1,"result":1}'));

        $this->assertInstanceOf(Request::class, $request);
        $this->assertInstanceOf(Response::class, $response);
    }

    #[DataProvider('invalidJsonPayloads')]
    public function test_parse_error(string $payload): void
    {
        try {
            $this->codec->parse($payload);
            $this->fail('Expected ParseErrorException');
        } catch (ParseErrorException $e) {
            $this->assertSame(ErrorCode::PARSE_ERROR, $e->getRpcCode());
            $this->assertInstanceOf(JsonRpcException::class, $e);
        }
    }

    public static function invalidJsonPayloads(): array
    {
        return [
            'empty' => [''],
            'truncated' => ['{'],
            'plain text' => ['not json'],
        ];
    }

    #[DataProvider('invalidMessagePayloads')]
    public function test_rejects_invalid_incoming_messages(mixed $data): void
    {
        try {
            $this->codec->decodeMessage($data);
            $this->fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            $this->assertSame(ErrorCode::INVALID_REQUEST, $e->getRpcCode());
        }
    }

    public static function invalidMessagePayloads(): array
    {
        return [
            'scalar' => ['hello'],
            'list' => [[1, 2]],
            'missing jsonrpc' => [(object) ['method' => 'm']],
            'wrong jsonrpc' => [(object) ['jsonrpc' => '1.0', 'method' => 'm']],
            'missing method' => [(object) ['jsonrpc' => '2.0']],
            'method not string' => [(object) ['jsonrpc' => '2.0', 'method' => 123]],
            'empty method' => [(object) ['jsonrpc' => '2.0', 'method' => '']],
            'params scalar' => [(object) ['jsonrpc' => '2.0', 'method' => 'm', 'params' => 'x']],
            'id bool' => [(object) ['jsonrpc' => '2.0', 'method' => 'm', 'id' => true]],
            'id array' => [(object) ['jsonrpc' => '2.0', 'method' => 'm', 'id' => [1]]],
        ];
    }

    #[DataProvider('invalidResponsePayloads')]
    public function test_rejects_invalid_responses(mixed $data): void
    {
        try {
            $this->codec->decodeResponse($data);
            $this->fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            $this->assertSame(ErrorCode::INVALID_REQUEST, $e->getRpcCode());
        }
    }

    public static function invalidResponsePayloads(): array
    {
        return [
            'scalar' => ['hello'],
            'missing jsonrpc' => [(object) ['id' => 1, 'result' => 1]],
            'wrong jsonrpc' => [(object) ['jsonrpc' => '1.0', 'id' => 1, 'result' => 1]],
            'missing id' => [(object) ['jsonrpc' => '2.0', 'result' => 1]],
            'id bool' => [(object) ['jsonrpc' => '2.0', 'id' => true, 'result' => 1]],
            'both result and error' => [(object) [
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => 1,
                'error' => (object) ['code' => -32603, 'message' => 'x'],
            ]],
            'neither result nor error' => [(object) ['jsonrpc' => '2.0', 'id' => 1]],
            'error not object' => [(object) ['jsonrpc' => '2.0', 'id' => 1, 'error' => 'bad']],
            'error missing code' => [(object) [
                'jsonrpc' => '2.0',
                'id' => 1,
                'error' => (object) ['message' => 'x'],
            ]],
            'error missing message' => [(object) [
                'jsonrpc' => '2.0',
                'id' => 1,
                'error' => (object) ['code' => -32603],
            ]],
            'error code not int' => [(object) [
                'jsonrpc' => '2.0',
                'id' => 1,
                'error' => (object) ['code' => '-32603', 'message' => 'x'],
            ]],
        ];
    }
}

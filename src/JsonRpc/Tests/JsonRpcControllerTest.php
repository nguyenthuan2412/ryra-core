<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ryra\Core\JsonRpc\Attributes\JsonRpcController;
use Ryra\Core\JsonRpc\Attributes\JsonRpcMethod;
use Ryra\Core\JsonRpc\Attributes\JsonRpcNamespace;
use Ryra\Core\JsonRpc\ErrorCode;
use Ryra\Core\JsonRpc\JsonRpcCodec;
use Ryra\Core\JsonRpc\JsonRpcServer;
use Ryra\Core\JsonRpc\Message\Request;
use Ryra\Core\JsonRpc\MethodRegistry;

enum ControllerTestStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
}

#[JsonRpcNamespace('math')]
class MathController
{
    #[JsonRpcMethod]
    public function sum(int $a, int $b): int
    {
        return $a + $b;
    }

    #[JsonRpcMethod]
    public function multiply(float $a, float $b): float
    {
        return $a * $b;
    }

    #[JsonRpcMethod(description: 'Say hello')]
    public function greet(string $name, string $greeting = 'Hello'): string
    {
        return "{$greeting} {$name}";
    }

    #[JsonRpcMethod]
    public function status(ControllerTestStatus $status): string
    {
        return $status->value;
    }

    #[JsonRpcMethod]
    public function optional(?string $value = null): ?string
    {
        return $value;
    }

    #[JsonRpcMethod]
    public function fail(): never
    {
        throw new \RuntimeException('controller boom');
    }
}

#[JsonRpcNamespace('user')]
class UserController
{
    #[JsonRpcMethod]
    public function getProfile(int $id): array
    {
        return ['id' => $id];
    }
}

#[JsonRpcController('admin', '/')]
class AdminController
{
    #[JsonRpcMethod]
    public function reset(): string
    {
        return 'reset';
    }

    #[JsonRpcMethod]
    public function message(Request $request): array
    {
        return [
            'method' => $request->method,
            'id' => $request->id,
        ];
    }
}

class PlainController
{
    #[JsonRpcMethod]
    public function ping(): string
    {
        return 'pong';
    }

    #[JsonRpcMethod]
    public function customName(): string
    {
        return 'custom';
    }
}

class ControllerDependency
{
    public string $value = 'injected';
}

class DependencyController
{
    public function __construct(private ControllerDependency $dependency) {}

    #[JsonRpcMethod]
    public function value(): string
    {
        return $this->dependency->value;
    }
}

#[JsonRpcNamespace('dup')]
class DupControllerA
{
    #[JsonRpcMethod]
    public function x(): void {}
}

#[JsonRpcNamespace('dup')]
class DupControllerB
{
    #[JsonRpcMethod]
    public function x(): void {}
}

class JsonRpcControllerTest extends TestCase
{
    private function server(): JsonRpcServer
    {
        $registry = new MethodRegistry(
            resolver: function (string $class): object {
                if ($class === DependencyController::class) {
                    return new DependencyController(new ControllerDependency());
                }

                return new $class();
            },
        );

        return new JsonRpcServer(new JsonRpcCodec(), $registry);
    }

    private function decode(?string $payload): array
    {
        $this->assertNotNull($payload);

        return \json_decode($payload, true);
    }

    private function call(JsonRpcServer $server, int|string $id, string $method, array $params = []): array
    {
        $payload = \json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]);

        return $this->decode($server->handle($payload));
    }

    public function test_registers_controller_methods_with_namespace(): void
    {
        $server = $this->server()->controller(MathController::class);

        $this->assertTrue($server->methods()->has('math.sum'));
        $this->assertTrue($server->methods()->has('math.greet'));
        $this->assertContains('math.sum', $server->methods()->methods());

        $metadata = $server->methods()->getControllerMethod('math.greet');
        $this->assertNotNull($metadata);
        $this->assertSame('Say hello', $metadata->attribute->description);
        $this->assertSame(MathController::class, $metadata->controller);
        $this->assertSame('greet', $metadata->method);

        $data = $this->call($server, 1, 'math.sum', ['a' => 2, 'b' => 3]);
        $this->assertSame(5, $data['result']);
    }

    public function test_supports_positional_params_and_type_casting(): void
    {
        $server = $this->server()->controller(MathController::class);

        $sum = $this->call($server, 1, 'math.sum', ['2', '3']);
        $this->assertSame(5, $sum['result']);

        $multiply = $this->call($server, 2, 'math.multiply', ['2.5', 4]);
        $this->assertEquals(10.0, $multiply['result']);
    }

    public function test_supports_default_values(): void
    {
        $server = $this->server()->controller(MathController::class);

        $default = $this->call($server, 1, 'math.greet', ['name' => 'An']);
        $this->assertSame('Hello An', $default['result']);

        $custom = $this->call($server, 2, 'math.greet', ['name' => 'An', 'greeting' => 'Hi']);
        $this->assertSame('Hi An', $custom['result']);
    }

    public function test_casts_backed_enum_parameter(): void
    {
        $server = $this->server()->controller(MathController::class);

        $valid = $this->call($server, 1, 'math.status', ['status' => 'active']);
        $this->assertSame('active', $valid['result']);

        $invalid = $this->call($server, 2, 'math.status', ['status' => 'nope']);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $invalid['error']['code']);
        $this->assertSame('status', $invalid['error']['data']['parameter']);
    }

    public function test_nullable_parameter_accepts_null_or_omitted(): void
    {
        $server = $this->server()->controller(MathController::class);

        $nullValue = $this->call($server, 1, 'math.optional', ['value' => null]);
        $this->assertNull($nullValue['result']);

        $omitted = $this->call($server, 2, 'math.optional');
        $this->assertNull($omitted['result']);
    }

    public function test_missing_required_parameter_returns_invalid_params(): void
    {
        $server = $this->server()->controller(MathController::class);

        $data = $this->call($server, 1, 'math.sum', ['a' => 1]);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $data['error']['code']);
        $this->assertSame('b', $data['error']['data']['parameter']);
        $this->assertStringContainsString('Missing required parameter "b"', $data['error']['message']);
    }

    public function test_invalid_parameter_type_returns_invalid_params(): void
    {
        $server = $this->server()->controller(MathController::class);

        $data = $this->call($server, 1, 'math.sum', ['a' => 'abc', 'b' => 2]);
        $this->assertSame(ErrorCode::INVALID_PARAMS, $data['error']['code']);
        $this->assertSame('a', $data['error']['data']['parameter']);
        $this->assertSame('integer', $data['error']['data']['expected']);
    }

    public function test_controller_exception_maps_to_internal_error(): void
    {
        $server = $this->server()->controller(MathController::class);

        $data = $this->call($server, 1, 'math.fail');
        $this->assertSame(ErrorCode::INTERNAL_ERROR, $data['error']['code']);
        $this->assertSame('controller boom', $data['error']['message']);
    }

    public function test_jsonrpc_namespace_attribute_alias_works(): void
    {
        $server = $this->server()->controller(UserController::class);

        $data = $this->call($server, 1, 'user.getProfile', ['id' => 5]);
        $this->assertSame(['id' => 5], $data['result']);
    }

    public function test_custom_separator_and_request_message_injection(): void
    {
        $server = $this->server()->controller(AdminController::class);

        $reset = $this->call($server, 1, 'admin/reset');
        $this->assertSame('reset', $reset['result']);

        $message = $this->call($server, 2, 'admin/message');
        $this->assertSame([
            'method' => 'admin/message',
            'id' => 2,
        ], $message['result']);
    }

    public function test_controller_without_namespace_uses_php_method_names(): void
    {
        $server = $this->server()->controller(PlainController::class);

        $this->assertSame('pong', $this->call($server, 1, 'ping')['result']);
        $this->assertSame('custom', $this->call($server, 2, 'customName')['result']);
    }

    public function test_resolves_controller_through_resolver(): void
    {
        $server = $this->server()->controller(DependencyController::class);

        $data = $this->call($server, 1, 'value');
        $this->assertSame('injected', $data['result']);
    }

    public function test_duplicate_method_registration_throws(): void
    {
        $server = $this->server()->controller(DupControllerA::class);

        $this->expectException(InvalidArgumentException::class);

        $server->controller(DupControllerB::class);
    }

    public function test_registering_same_controller_twice_is_idempotent(): void
    {
        $server = $this->server();
        $server->controller(MathController::class);
        $server->controller(MathController::class);

        $this->assertCount(6, $server->methods()->controllerMethods());
    }
}

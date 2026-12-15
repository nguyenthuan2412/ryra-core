# Component JsonRpc

Generic JSON-RPC 2.0 implementation: message models, validation/codec, batch handling,
method registry, server, bidirectional client, and transports.

It has no knowledge of MCP. MCP can be built on top of this component as a profile
(initialize lifecycle, tools/resources/prompts methods, MCP transports).

## Register service provider

```php
\Ryra\Core\JsonRpc\JsonRpcServiceProvider::class
```

## Controller (NestJS-style)

Declare a namespace on the controller class and methods with `#[JsonRpcMethod]`:

```php
use Ryra\Core\JsonRpc\Attributes\JsonRpcMethod;
use Ryra\Core\JsonRpc\Attributes\JsonRpcNamespace;

#[JsonRpcNamespace('math')]
class MathController
{
    #[JsonRpcMethod]
    public function sum(int $a, int $b): int
    {
        return $a + $b;
    }

    #[JsonRpcMethod(description: 'Multiply two numbers')]
    public function multiply(float $a, float $b): float
    {
        return $a * $b;
    }
}
```

- `#[JsonRpcNamespace('math')]` registers methods as `math.sum`, `math.multiply`.
- `#[JsonRpcController('math')]` is equivalent to `JsonRpcNamespace`.
- Custom separator: `#[JsonRpcController('admin', '/')]` => `admin/reset`.
- `#[JsonRpcMethod]` only declares metadata (`description`); the JSON-RPC method name
  is derived from the PHP function name (plus the controller namespace).
- Parameters support both named (`{"a":1,"b":2}`) and positional (`[1,2]`) params,
  defaults, nullable values, scalar casting, backed enums, and injecting the current
  `Request`/`Notification` message into a typed parameter.

Register controllers programmatically:

```php
$server->controller(MathController::class);
// or
$server->controllers([MathController::class, UserController::class]);
```

Or in the module `.module.php` file:

```php
return [
    'name' => 'Math',
    'jsonrpc' => [
        MathController::class,
    ],
];
```

## Server

```php
use Ryra\Core\JsonRpc\Exception\InvalidParamsException;
use Ryra\Core\JsonRpc\JsonRpcServer;

$server = new JsonRpcServer();

$server->on('sum', function (array $params, $request): int {
    if (!isset($params['a'], $params['b'])) {
        throw new InvalidParamsException('a and b are required');
    }

    return (int) $params['a'] + (int) $params['b'];
});

// Single message or batch. Returns encoded response, or null for notifications.
$response = $server->handle('{"jsonrpc":"2.0","id":1,"method":"sum","params":{"a":1,"b":2}}');
// {"jsonrpc":"2.0","id":1,"result":3}

// HTTP controller integration: just pass the raw body and return the response body.
```

### Stdio server

```php
use Ryra\Core\JsonRpc\Transport\StreamTransport;

$transport = new StreamTransport(STDIN, STDOUT);

$server->serve($transport);
```

`StreamTransport` uses newline-delimited JSON by default, suitable for MCP stdio.
`ContentLengthFraming` is also available for header-framed streams.

### Notifications

Requests without an `id` are notifications. They never produce a response. Errors thrown
while handling a notification can be observed with:

```php
$server->onNotificationError(function ($notification, \Throwable $e): void {
    // log...
});
```

## Client

```php
use Ryra\Core\JsonRpc\JsonRpcClient;

$client = new JsonRpcClient($transport);

$result = $client->request('sum', ['a' => 1, 'b' => 2]);

$client->notify('ping');

// Handle requests/notifications initiated by the server while waiting for responses.
$client->on('sample', function (array $params) {
    return ['text' => 'result'];
});
```

`JsonRpcClient::request()` waits for the response with the matching id. If the server sends
a request or notification in the meantime, the client dispatches it through `on()` handlers
and continues waiting, so bidirectional flows are supported.

## Error handling

Handlers may throw:

- `InvalidParamsException` -> `-32602`
- `MethodNotFoundException` -> `-32601` (also thrown automatically for unknown methods)
- `ServerErrorException` -> custom code in `-32099..-32000`
- Any other `Throwable` -> `-32603`

JSON-RPC standard error codes are available in `Ryra\Core\JsonRpc\ErrorCode`.

## Batch

- Batch with requests and notifications: returns an array with responses only for requests.
- Batch with only notifications: returns `null` (nothing is sent).
- Empty batch `[]` or non-object payloads: single Invalid Request error response.

# gRPC

Write service and message using **PHP class + attribute**, framework automatically generates file `.proto`. You don't have to write `.proto` by hand.

No need for `protoc`, `google/protobuf` or ext `protobuf`:

- Encode/decode: framework that automatically reads/writes wire format protobuf. The first time you encounter a class `#[Message]`, the framework generates a separate encoder/decoder for that class (read/write directly property ⇄ bytes), writes it to `storage/runtime/grpc/` and caches it in the worker. The code is in the file for OPcache/JIT to be optimized, so production needs to enable `opcache.enable_cli=1` and JIT (Swoole runs using CLI). Editing the class will automatically regenerate the old file.
- Transport: HTTP/2 by Swoole. The gRPC server runs **on the same port** as the HTTP server.

```
#[Message] / #[Service] (class PHP)  ⇄  binary protobuf          (at runtime)
#[Message] / #[Service]  ──grpc:proto──▶  file .proto           (send to another team)
file .proto of another team ──grpc:dto──▶  #[Message] / #[Service] (call their service)
```

## 1. Install

No need to install anything else. Server must enable HTTP/2. In [config/app.php](../../config/app.php) `Constant::OPTION_OPEN_HTTP2_PROTOCOL => true` is already enabled.

Configuration is located at [config/grpc.php](../../config/grpc.php):

```dotenv
GRPC_ENABLED=true
GRPC_CLIENT_ADDRESS=127.0.0.1:9090
```

## 2. Message

Message is a normal class. Each public property is a field.

```php
namespace Ryra\Modules\User\Grpc;

use Ryra\Core\Grpc\Attributes\Field;
use Ryra\Core\Grpc\Attributes\Message;
use Ryra\Core\Grpc\Protobuf\Type;

#[Message(comment: 'User information')]
final class User
{
    public function __construct(
        #[Field(1)] public int $id = 0,
        #[Field(2)] public string $name = '',
        #[Field(3)] public ?string $email = null,                                // optional string
        #[Field(4)] public UserStatus $status = UserStatus::Active,              // enum
        #[Field(5, type: Type::String)] public array $tags = [],                 // repeated string
        #[Field(6, type: Type::Int64, key: Type::String)] public array $stats = [], // map<string, int64>
        #[Field(7)] public ?Address $address = null,                             // message con
        #[Field(8, type: Address::class)] public array $addresses = [],          // repeated Address
        #[Field(9)] public ?\DateTimeImmutable $createdAt = null,                // google.protobuf.Timestamp
        #[Field(10, type: Type::Sint32)] public int $score = 0,                  // change number type
    ) {}
}

enum UserStatus: int   // enum must be int-backed
{
    case Active = 1;
    case Banned = 2;
}
```

The proto type is inferred from the PHP type:

| PHP | Proto |
|-----|-------|
| `int` | `int64` (changed to `type: Type::Int32`, `Sint64`, `Uint32`, `Fixed64`, ...) |
| `float` | `double` (or `Type::Float`) |
| `bool` | `bool` |
| `string` | `string` (or `Type::Bytes`) |
| `?string`, `?int`, ... | `optional ...` (distinguishes "not sent" from null) |
| Other classes | message |
| Enum int-backed | enum. If the enum does not have the case `0`, the framework automatically adds `XXX_UNSPECIFIED = 0`. |
| `DateTimeInterface`, `DateTimeImmutable`, Carbon | `google.protobuf.Timestamp` |
| `array` + `#[Field(type: X)]` | `repeated X` |
| `array` + `#[Field(type: V, key: K)]` | `map<K, V>` |

Other options:

- `#[Field]` is not required. If omitted, the number of fields automatically increases in the order of declaration. **Always set a fixed number**, because changing the number will destroy compatibility with the old client.
- `#[Field(name: 'user_id')]` rename field in proto. The default is snake_case of the property name.
- `#[Field(deprecated: true)]` and `#[Field(comment: '...')]`.
- `#[Ignore]` to ignore a property.
- `#[Message(package: 'common.v1')]` puts messages into separate packages. If not declared, the message belongs to the package of the first service that uses it.
- `#[Enum(prefix: false)]`: do not add enum name before value name.
- Property can be `readonly`. When decoding, the framework does not call the constructor.

## 3. Service

```php
namespace Ryra\Modules\User\Grpc;

use Ryra\Core\Container\Inject;
use Ryra\Core\Grpc\Attributes\Rpc;
use Ryra\Core\Grpc\Attributes\Service;
use Ryra\Core\Grpc\Exception\GrpcException;
use Ryra\Core\Grpc\Server\ServerContext;

#[Service(package: 'user.v1')]
class UserService
{
    #[Inject]
    protected UserRepository $users;   // DI is like a controller

    // unary
    public function getUser(GetUserRequest $request, ServerContext $context): User
    {
        $user = $this->users->find($request->id)
            ?? throw GrpcException::notFound('User not found');

        $context->setTrailer('x-cache', 'miss');
        return $user;
    }

    // streaming server: returns Generator / iterable, declares the return message type
    #[Rpc(response: User::class)]
    public function listUsers(ListUsersRequest $request): \Generator
    {
        foreach ($this->users->paginate($request->page) as $user) {
            yield $user;
        }
    }

    // client streaming: iterable parameter, declares the type of message received
    #[Rpc(request: User::class)]
    public function importUsers(iterable $users): ImportResult
    {
        $count = 0;
        foreach ($users as $user) {
            $this->users->save($user);
            $count++;
        }
        return new ImportResult($count);
    }

    // no parameters or returns void => google.protobuf.Empty
    public function ping(): void {}
}
```

Rules:

- Every public method declared in the class is rpc. Use `#[Ignore]` to skip a method.
- The default rpc name is the method name with the first letter capitalized (`getUser` → `GetUser`). Change to `#[Rpc(name: 'FetchUser')]`.
- The parameter type `ServerContext` is optional and can be placed in any position.
- `#[Service]` can be placed on **interface**. The server implements that interface, and the client only needs the interface to call.

Register the service in the module file:

```php
// modules/user/user.module.php
return [
    'name' => 'User',
    'grpc_services' => [
        UserService::class,
    ],
];
```

Or register globally in `config/grpc.php` → `services`.

### ServerContext

```php
$context->metadata('x-request-id');   // header sent by the client
$context->bearerToken();              // from the authorization header
$context->timeRemaining();            // number of seconds remaining according to grpc-timeout
$context->isExpired();
$context->setHeader('x-a', '1');      // response header
$context->setTrailer('x-b', '2');     // trailer
$context->set('user', $user);         // transmit data from interceptor to service
$context->fullMethod();               // /user.v1.UserService/GetUser
```

### Error

```php
throw new GrpcException(Code::FAILED_PRECONDITION, 'Insufficient balance', ['x-balance' => '0']);
throw GrpcException::invalidArgument('name is required');
throw GrpcException::unauthenticated();
```

A non-caught exception will return `INTERNAL`. When `APP_DEBUG=true`, the error message will contain the class name and exception content.

## 4. Export .proto file

There is no build step: after editing the message/service, it can run immediately.

```bash
php ryra grpc:proto           # Export the clean .proto to the proto/ folder to send to other teams (Go, Node, Java, ...)
php ryra grpc:proto --dry-run # just print to the screen
php ryra grpc:list            # list rpcs
```

Each proto package generates a file, for example `user.v1.proto`:

```proto
syntax = "proto3";

package user.v1;

import "google/protobuf/timestamp.proto";

service UserService {
  rpc GetUser(GetUserRequest) returns (User);
  rpc ListUsers(ListUsersRequest) returns (stream User);
}

message User {
  int64 id = 1;
  string name = 2;
  optional string email = 3;
  ...
}
```

Add options for other languages via `config/grpc.php` → `proto.options`, for example `'go_package' => 'example.com/gen/userpb'`.

## 5. Interceptor

```php
use Ryra\Core\Grpc\Server\Interceptor;

class AuthInterceptor implements Interceptor
{
    public function intercept(mixed $request, ServerContext $context, Closure $next): mixed
    {
        if ($context->service->package === 'grpc.health.v1') {
            return $next($request, $context);
        }
        $user = $this->jwt->verify($context->bearerToken() ?? '')
            ?? throw GrpcException::unauthenticated();
        $context->set('user', $user);

        return $next($request, $context);
    }
}
```

Declare in `config/grpc.php` → `interceptors`. Interceptors run in the order they are declared.

## 6. Client

Declaring the connection in `config/grpc.php` → `clients`:

```php
'clients' => [
    'default' => ['address' => '127.0.0.1:9090', 'timeout' => 5.0],
    'payment' => ['address' => 'payment.internal:443', 'ssl' => true, 'metadata' => ['x-api-key' => '...']],
],
```

```php
use Ryra\Core\Grpc\Facade\Grpc;

// Call via class/interface with #[Service] (recommended)
$users = Grpc::service(UserService::class);
$user = $users->getUser(new GetUserRequest(1));

foreach ($users->listUsers(new ListUsersRequest(page: 1)) as $user) { ... }

$result = $users->importUsers([$user1, $user2]);

$users->withMetadata(['authorization' => "Bearer $token"])
    ->withTimeout(2.0)
    ->getUser(new GetUserRequest(1));

// Call by path
$user = Grpc::connection('default')->unary('/user.v1.UserService/GetUser', new GetUserRequest(1), User::class);
```

- The client runs on coroutine (`Swoole\Coroutine\Http2\Client`) and has a connection pool (`max_connections`). Multiple coroutines can be called in parallel.
- If called outside of a coroutine (for example in a command), the client wraps the call in `Coroutine\run`.
- When the server returns an error, the client throws `GrpcException`, reading the error code via `$e->status`.

## 7. Use the available .proto file (`grpc:dto`)

When you need to call or implement a service that another team has defined with `.proto`, generate a DTO from that file:

```bash
php ryra grpc:dto proto/vendor/payment.proto --module=Billing
# => modules/billing/src/Grpc/Payment/V1/{ChargeRequest,ChargeReply,PaymentService,...}.php
#    namespace Ryra\Modules\Billing\Grpc\Payment\V1

php ryra grpc:dto a.proto b.proto --namespace='App\Grpc' --output=app/Grpc   # Do not use modules
php ryra grpc:dto payment.proto --module=Billing -I proto/vendor               # folder to find the import file
php ryra grpc:dto payment.proto --module=Billing --dry-run                     # just print to the screen
```

- The file named `import` will be generated. Import is searched in the folder of the file being imported, folders `-I`, `config/grpc.php` → `dto.include_paths` and the project root folder.
- Each proto package is a sub namespace (`payment.v1` → `Payment\V1`). Nested messages/enums are flattened: `Order.Item` → `OrderItem`.
- The service generated is **interface** `#[Service]`. The client calls directly through the interface, the server implements that interface:

```php
use Ryra\Modules\Billing\Grpc\Payment\V1\{ChargeRequest, PaymentService};

$reply = Grpc::service(PaymentService::class, 'payment')->charge(new ChargeRequest(amount: 1000));

class PaymentServiceImpl implements PaymentService
{
    public function charge(ChargeRequest $request, ServerContext $context): ChargeReply { ... }
}
```

- The generated class has the header `DO NOT EDIT`. When `.proto` changes, run the command again (the old file is overwritten).
- Supports: proto3, message, enum, service (unary/stream), `repeated`, `map`, `optional`, `oneof`, nested message, `import`, `google.protobuf.Timestamp`, `google.protobuf.Empty`, comment.
- `oneof`: each field in oneof becomes a separate nullable property. The framework does not self-check that only one field is assigned.
- Not supported (clear error message): proto2, editions, `extensions`/`extend`, `group`, other well-known types (`Duration`, `Any`, `Struct`, wrapper, ...).

## 8. Health check

Standard service `grpc.health.v1.Health/Check` is available, can be used with Kubernetes probe and `grpc_health_probe`. Turn off with `'health' => false`.

```php
use Ryra\Core\Grpc\Health\HealthService;
use Ryra\Core\Grpc\Health\ServingStatus;

HealthService::setStatus('user.v1.UserService', ServingStatus::NOT_SERVING);
```

## 9. Test with grpcurl

```bash
php ryra grpc:proto
grpcurl -plaintext -import-path proto -proto example.v1.proto \
  -d '{"name":"Ryra"}' localhost:9090 example.v1.GreeterService/SayHello
```

Module `example` has a sample service available at [modules/example/src/Grpc](../../modules/example/src/Grpc).

## 10. Current limit

- **Buffered streaming**: Swoole 5.1 does not support `write()` over HTTP/2. The streaming server collects all messages before sending them once. Client streaming also only processes after receiving enough requests. The results still comply with gRPC standards, but do not push data in real time. Bidirectional streaming is not yet supported.
- There is no gRPC server reflection yet. When using grpcurl or Postman, you need to point to the file `.proto`.
- `uint64`/`fixed64` is greater than `PHP_INT_MAX` which is read as a negative number (same bits, PHP does not have 64-bit unsigned integers).
- Decode field `string` does not check for valid UTF-8.
